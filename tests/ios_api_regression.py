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
static_check(project_yml.count('MARKETING_VERSION: "4.49.1"') == 3 and project_yml.count('CURRENT_PROJECT_VERSION: "87"') == 3,
             'the app, widget and Mac app are version 4.49.1 (87)')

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
             and 'HelpedPicker("Goal worked on", errorName: "Goal worked on", selection: $goalId)' in complete_sheet
             and 'HelpedPicker("Service delivered", errorName: "Service delivered", selection: $category)' in complete_sheet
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
# 4.45.0 round 2, last piece: the survey-by-phone form asks before it throws away typed answers
# (it was the one form whose Cancel closed with what was typed), through the shared guard, so on
# the Mac it has the same keys as every other form's question.
static_check('private var hasChanges: Bool { !satisfaction.isEmpty || !goalsMet.isEmpty || !comments.isEmpty }' in phone_sheet
             and 'Button("Cancel") { if hasChanges { askingDiscard = true } else { dismiss() } }.disabled(busy)' in phone_sheet
             and '.discardChangesGuard(hasChanges: hasChanges, busy: busy, question: "Discard these survey answers?", asking: $askingDiscard) {' in phone_sheet
             and 'Button("Cancel") { dismiss() }' not in phone_sheet,
             '4.45.0 round 2: Survey answers by phone asks "Discard these survey answers?" before Cancel, a swipe down or the escape gesture throws away what was typed')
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
             and re.search(r'Button\(cancelLabel\) \{\s*startGate\.close\(\)\s*if recordingHere \{ askingStopToLeave = true \}\s*else if hasChanges \{ askingDiscard = true \} else \{ dismiss\(\) \}', clients_swift)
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
# 4.45.0 (IP1): the request's one stop is its first line (its words), not the whole row.
static_check(portal_row.index('.accessibilityLabel(r.spoken)') < portal_row.index('Label(r.offered.isEmpty ? "Offer times" : "Offer different times"')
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
             and reads_input(api_case('referrals'), 'who') and sends(api_case('referrals'), 'heading') and 'api_449_paged($refTotal, ' in api_case('referrals')   # 4.49.0: total, limit, offset and more
             and 'contact_text' in api_case('referrals') + php('inc/referral_request.php')
             and 'referral_who_sql(' in api_case('referrals') and 'referral_who_sql(' in php('referrals.php'),
             'S19: Referrals has the website\'s Status (open first) and Show filters, quiet, says the new count once, and shows each referral\'s contact date')

# S21: Pre-ETS cohorts.
new_cohort = between(programs_swift, 'struct CohortNewSheet: View {', '\n}\n')
cohort_change = swift_func(programs_swift, 'private func cohortChange(_ action: String, _ body: [String: Any]) async {')
static_check(all(s in new_cohort for s in ('label: "Cohort name (required)"', 'label: "School / district"', 'HelpedPicker("Coordinator", errorName: "Coordinator", selection: $coordinatorId)',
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
# 4.49.0: the heading counts the sessions shown once more are fetched, and the session's one stop
# is where VoiceOver is put when "Show more sessions" adds a page.
sessions_block = between(programs_swift, ': "Recent sessions") {', 'if let active = d.active {')
static_check('.accessibilityElement(children: .combine)\n                            .accessibilityFocused($focusedSession, equals: s.id)\n                            // 4.37.0 (S21): a visible button after the session\'s one stop.\n                            if s.canDelete {' in sessions_block,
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

static_check('.discardQuestion("Discard this letter?", asking: $askingDiscard, message:' in letters_swift
             # 4.45.0 round 2 (WM2-2): the same words and buttons, through the app's shared question
             # (on the iPhone the same dialog; on the Mac the alert with its keys).
             and '.discardQuestion("Discard this letter?", asking: $askingDiscard, message: "What you changed in this letter is not saved.",\n                             discard: "Discard") { dismiss() }' in letters_swift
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
 "sessions":[{"id":9,"session_date":"2026-10-01","activity":"Workplace Readiness","topic":null,"duration_min":60,"present_n":"1","present_names":["Synthetic Client"],"absent_names":[],"text":"October 1, 2026, 60 min","can_delete":true},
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
             and 'HelpedPicker("Another client", errorName: "Another client", selection: $other)' in auth_swift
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
             and 'if isRemote && meetingMake.isEmpty {' in new_sheet and 'HelpedPicker("Training track", errorName: "Training track", selection: $selectedTrack)' in new_sheet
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
 "can_open_client":true,"owed_text":"$1,149.99 owed (part-paid), 3 days past due","date_lines":["Created October 1, 2026","Submitted October 10, 2026","Due November 16, 2026"],"days_overdue":3},
 {"id":10,"invoice_number":"INV-0010","status":"Draft","created_at":"2026-09-01","owed_text":null,"date_lines":["Created September 1, 2026"],"days_overdue":null},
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
      && invoiceDatesLine(inv.invoices[0]) == "Created October 1, 2026, Submitted October 10, 2026, Due November 16, 2026"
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
# 4.46.0: API.swift's note models and offline entry text use the session drafts' models and rules
# (the Foundation-only part of SessionUpdates.swift).
_su_all = (root / 'ios/Sources/SessionUpdates.swift').read_text()
source += '\n' + _su_all[_su_all.index('// MARK: - Models and rules (Foundation only)'):_su_all.index('// MARK: - Note form rows')]
# 4.49.0: with the one comma rule those hours are read by (TypedNumber, CaseManagementApp.swift).
source += '\n' + swift_decl((root / 'ios/Sources/CaseManagementApp.swift').read_text(), 'enum TypedNumber')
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
static_check('BusyLabel(title: "Sign in with Microsoft", busy: microsoftBusy)' in ms_button and '.borderedButton()' in ms_button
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
             and 'options: PhoneMicrophone.options' in begin_fn and '.allowBluetoothHFP' not in rec_swift and '.defaultToSpeaker' in rec_swift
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
check(try! d.decode(CondensedPartReply.self, from: Data(#"{"ok":true,"text":"Condensed.","shortened":true}"#.utf8)).shortened == true
      && (try! d.decode(CondensedPartReply.self, from: Data(#"{"ok":true,"text":"Condensed."}"#.utf8))).shortened == nil, "Audit 11: shortened is read, and may be missing")
let nr = try! d.decode(NoteRecording.self, from: Data(#"{"recorded_at":"2026-12-08 14:05:00","duration_seconds":3900,"consent_confirmed_at":"2026-12-08 14:04:30","spoken_notice":true,"app":"iPhone app","recorded_by_name":"Synthetic Staff","summary":"Drafted from a session recording made in the iPhone app on December 8, 2026 (1 hour 5 minutes)."}"#.utf8))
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
             and 'excludes:' not in mac_target.split('\n  CaseManagementWidget:', 1)[0].split('targets:', 1)[-1],
             '4.41.0: a native Mac target shares the iPhone Sources (4.45.0: all of them, the App Intents and the widget\'s day summary too)')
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
# 4.45.0 replaces 4.41.0's "not on the Mac": the same switch on every device (checked again below, "4.45.0 leftovers").
static_check('#if' not in api441.split('func aiHas', 1)[1].split('\n    }', 1)[0]
             and 'aiEnabled && aiFeatures.contains(key)' in api441.split('func aiHas', 1)[1].split('\n    }', 1)[0],
             '4.45.0: the voice assistant is offered on the Mac as on the iPhone (4.41.0 held it back)')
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
             # 4.45.0 (MC1): an open sheet is hidden under the lock and shown again with what was typed
             # in it (see the 4.45.0 block); other panels are still put away.
             and 'for window in NSApp.windows where window !== main && window !== lockWindow && window.isVisible' in lock441,
             'L-H1: while locked the Mac window draws only the lock screen (no sidebar, sheet, toolbar or record title); other panels are put away')
static_check('.keyboardShortcut(.defaultAction)' in between(lock441, 'struct MacUnlockButton', '\n}\n')
             and '.focused($focused)' in lock441 and '.accessibilityFocused($voiceOverFocused)' in lock441
             and '.modifier(MacUnlockButton())' in app441,
             'L-H1: Return chooses Unlock, which has the keyboard and VoiceOver focus')
cmds441 = between(mac441, 'struct MacCommands: Commands {', '\n}\n')
static_check('&& !lock.handedOver' in cmds441 and 'private var canSwitch: Bool { ready && !window.sheetOpen }' in cmds441
             # 4.44.0: File › New (Command-N) is the ninth command that waits for an open sheet;
             # 4.45.0: the Actions menu's items (one with a shortcut, one without) are two more,
             # and its Voice Assistant command (from any screen) is the twelfth;
             # Go > Administration (administrators only) is the thirteenth;
             # 4.49.0: Go > Reports, billing and more (website pages) is the fourteenth.
             and cmds441.count('.disabled(!canSwitch') == 14 and cmds441.count('.disabled(!ready)') == 2,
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
# 4.45.0 (IP1): nor on the iPhone, so hidesRowButtons is gone.
static_check(not any('hidesRowButtons' in p.read_text() or 'accessibilityHidden(A11y.isVoiceOverRunning)' in p.read_text()
                     for p in (ios441 / 'Sources').glob('*.swift')),
             'L-M4: no button is hidden from VoiceOver on the Mac (4.45.0: or on the iPhone)')
# 4.45.0 (I3): the two pages are shown inside the app, so the rows no longer say "opens in your browser".
static_check('webRow("User guide", "book.closed", .userGuide)' in mac441 and 'sectionRow(title, systemImage, section)' in between(mac441, 'private func webRow(', '\n    }\n')
             and '.tag(section)' in between(mac441, 'private func sectionRow(_ title: String', '\n    }\n')
             and 'CommandGroup(replacing: .help)' in cmds441 and 'CommandGroup(replacing: .textEditing)' in cmds441,
             'L-M5/low: the website rows are sidebar rows and Help menu items; Command-F is only Search Clients')
static_check(' (macOS \\(os.majorVersion).\\(os.minorVersion))' in (ios441 / 'Sources' / 'API.swift').read_text()
             and 'SCDynamicStoreCopyComputerName(nil, nil)' in (ios441 / 'Sources' / 'API.swift').read_text(),
             'low: the Mac is named "<computer name> (macOS X.Y)"')
# 4.45.0: the Mac's usage texts name the voice assistant too, in the iPhone's words.
static_check('NSMicrophoneUsageDescription: The microphone is used to record sessions you choose to record and for the hands-free voice assistant. Recordings stay on this Mac.' in proj441
             and 'NSSpeechRecognitionUsageDescription: Speech recognition turns session recordings into text on this Mac; recordings never leave it. Spoken commands for the voice assistant are recognized on this Mac when it supports that; otherwise they are sent to Apple to be recognized.' in proj441
             and 'this iPhone' not in between(proj441, 'path: Mac/Info.plist', 'ITSAppUsesNonExemptEncryption'),
             'low: the Mac usage texts (4.45.0: with the voice assistant)')
# The Mac app's file carries the display name (an app TestFlight installs keeps its built name:
# as CaseManagementMac.app it was not found in the Applications folder); the module keeps its name.
static_check('PRODUCT_NAME: $(CMS_MAC_PRODUCT_NAME)' in mac_target and 'PRODUCT_MODULE_NAME: CaseManagementMac\n' in mac_target
             and 'PRODUCT_NAME: CaseManagementMac\n' not in mac_target
             and '\n    CMS_MAC_PRODUCT_NAME: $(CMS_DISPLAY_NAME)\n' in proj441.split('\ntargets:', 1)[0],
             'low: the Mac app is built under its display name (CMS_MAC_PRODUCT_NAME), not as CaseManagementMac.app')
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
# 4.45.0 (MC15): Transformations (3) and Speech (2) are off with no text field too.
static_check(cmds441.count('.disabled(!text.editing)') == 11 and 'NSApp.keyWindow?.firstResponder as? NSTextView' in mac441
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
static_check('guard let self, !self.screenLocked else { return }' in lock441 and 'if window.isSheet || window.sheetParent != nil {' in lock441 and '} else if window is NSPanel {' in lock441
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
             # 4.45.0: the microphone is the voice assistant's too.
             and 'NSMicrophoneUsageDescription: The microphone is used to record sessions you choose to record and for the hands-free voice assistant. Recordings stay on this Mac.' in mac_target442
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
# After 4.47.1: voice processing on a real call turned VoiceOver and the call down and cut both off as it started.
_mac_swift = [p for p in sorted((root / 'ios' / 'Mac').glob('*.swift'))]
static_check(len(_mac_swift) > 5 and not any('setVoiceProcessingEnabled' in p.read_text() or 'OtherAudioDucking' in p.read_text() for p in _mac_swift + [root / 'ios' / 'Sources' / 'SessionRecording.swift'])
             and 'mainMixerNode' not in cap442 and 'outputNode' not in cap442
             and 'guard Self.hasMicrophone(engine.inputNode) else { return nil }' in cap442
             and 'guard Self.hasMicrophone(engine.inputNode) else { return false }' in cap442
             and 'Wear headphones.' in rec442 and 'Text(RecordingRules.speakersWarning)' in ui442
             and 'AVAudioRecorder(url: url, settings: RecordingStore.recordSettings)' in rec442,
             'Call recording never turns on echo cancellation (it turns down and interrupts VoiceOver and the call) and does not use the sound output; the room as before')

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
resume442 = between(cap442, 'case .paused:\n            // The microphone went while paused', 'case .ready:')
static_check(resume442.index('engine.start()') < resume442.index('writer.ring.setPaused(false)')
             and 'guard (try? engine.start()) != nil else { return false }' in resume442
             and 'static let couldNotResume = "The recording could not go on. It is still paused.' in rec442
             and 'announce(RecordingRules.couldNotResume)' in swift_func(rec442, 'func resume() {'),
             '4.42.0 CH3: on resume the microphone starts first; the call is taken again only after, and a failed start stays paused and says so')

# After 4.47.1: the recording audit (2026-12-15).
gate_fn = consent442
static_check(gate_fn.index('startGate.open()') < gate_fn.index('confirmRecordingConsent(') < gate_fn.index('guard startGate.isOpen else {') < gate_fn.index('recorder.begin(')
             and 'startGate.close()' in between(notes442, 'Button(cancelLabel) {', '.disabled(busy)')
             and 'startGate.close()' in between(notes442, '.onDisappear {\n            startGate', 'recorder.onStop = nil')
             and '@MainActor final class RecordingStartGate {' in rec442,
             'Audit 1: Cancel, or the form closing, while a recording is being started means it does not start')
resume_fn = swift_func(rec442, 'func resume() {')
static_check('ready = (try? AVAudioSession.sharedInstance().setActive(true)) != nil' in resume_fn and 'if ready && recorder.record() {' in resume_fn
             and '#if os(macOS)' not in resume_fn and resume_fn.index('recorder.record()') < resume_fn.index('pausedByInterruption = false'),
             'Audit 7: a Resume that fails is said on the iPhone too, and the reminder after a call is kept')
wake_fn = swift_func(rec442, 'private func wokeUp() {')
static_check('pause()' in swift_func(rec442, 'private func wentToSleep() {') and 'segmentStart = Date()' not in wake_fn
             and 'announceQueued(RecordingRules.pausedBySleep)' in wake_fn and 'if phase == .notice { finish(.staff); return }' in wake_fn,
             'Audit 6: after sleep the recording stays paused until Resume is chosen, and says so')
static_check('self?.currentTime = seconds' not in cap442 and 'max($0, abs($1))' in cap442 and 'r.isMeteringEnabled = true' in rec442
             and 'watchMicrophone(now)' in tick_fn and 'if recorder.microphoneSilent { Text(RecordingRules.noMicrophoneSound) }' in rec442,
             'Audit 5: the microphone is listened for while recording (the room and a call), said once and shown')
restart_fn = swift_func(cap442, 'private func tryMicrophone(round: Int, attempt: Int) {')
static_check('RecordingRules.microphoneRetryDelays' in restart_fn and 'if state == .recording { failed() }' in restart_fn
             and 'guard round == restartRound' in restart_fn and 'state = .stopped\n        restartRound += 1' in cap442,
             'Audit 10a: after a sound device change the microphone is tried for 10 seconds before the recording stops')
static_check('kAudioHardwarePropertyDefaultInputDevice' in cap442 and 'if call ? microphone.callBluetooth : microphone.bluetooth, let name = microphone.name {' in ui442
             and notes442.count('MacMicrophoneNotice(call: ') == 2 and 'MacMicrophoneNotice()' not in notes442 and 'RecordingRules.limitInConsent + microphoneInConsent' in notes442
             and 'AudioObjectSetPropertyData' not in between(cap442, '@MainActor final class MacMicrophone: ObservableObject {', '\n}\n') and cap442.count('AudioObjectSetPropertyData') == 2,
             'Audit 10b: the consent question names the Mac\'s microphone; a Bluetooth one is warned of; the Mac\'s sound settings are never changed')
# 4.48.3 (2026-12-31: a call recorded with AirPods as microphone and output lost the call's sound).
_engine4483 = swift_func(cap442, 'private func makeEngine() -> AVAudioEngine? {')
_use4483 = swift_func(cap442, 'private static func use(_ device: AudioObjectID, for engine: AVAudioEngine) -> Bool {')
_restart4483 = swift_func(cap442, 'private func microphoneRestarted(newEngine: Bool) -> Bool {')
_mic4483 = between(cap442, '@MainActor final class MacMicrophone: ObservableObject {', '\n}\n')
_tap4483 = between(cap442, 'final class MacTapCapture: @unchecked Sendable {', '\n/// A call recorded on the Mac')
static_check(_engine4483.index('MacMicrophone.shared.callDevice') < _engine4483.index('Self.hasMicrophone(engine.inputNode)')
             and 'if Self.use(device, for: engine) {' in _engine4483 and 'MacMicrophone.shared.refuseOwn()' in _engine4483
             and 'inputDevice(of: engine) == device else { return false }' in _use4483 and 'abs(format.sampleRate - rate) < 1' in _use4483
             and _use4483.index('if inputDevice(of: engine) != device {') < _use4483.index('AudioUnitSetProperty(unit, kAudioOutputUnitProperty_CurrentDevice')
             and 'var callDevice: AudioObjectID? { bluetooth && !ownRefused && builtInDevice != AudioObjectID(kAudioObjectUnknown) ? builtInDevice : nil }' in _mic4483
             and 'announceQueued(RecordingRules.macOwnMicrophoneRefused(name))' in swift_func(cap442, 'private func startMicrophone() -> Bool {')
             and 'MacMicrophone.shared.allowOwn()' in swift_func(cap442, 'func prepare() -> Bool {')
             and 'var callBluetooth: Bool { bluetooth && callDevice == nil }' in _mic4483 and 'kAudioDeviceTransportTypeBuiltIn' in _mic4483
             and 'micName = MacMicrophone.shared.callName' in cap442 and 'bluetooth: MacMicrophone.shared.callBluetooth' in cap442
             and 'if recordingCall, mic.callDevice != nil, let own = mic.builtInName, let headset = mic.name {' in notes442
             and 'RecordingRules.macMicrophoneInsteadLine(own, headset: headset)' in notes442
             and '"Microphone: \\(builtIn). The Mac\'s own microphone is used so the sound in \\(headset) stays at full quality."' in rec442,
             '4.48.3: a call on the Mac is recorded from the Mac\'s own microphone when the default one is a Bluetooth headset\'s (set on the engine before its format is read, checked, and said when it cannot be), the consent question says so, and only a Mac with no microphone of its own is still warned')
static_check('if newEngine || (wanted == nil && ownMicrophone) {' in _restart4483 and 'guard Self.use(wanted, for: engine) else { return replaceEngine()' in _restart4483
             and '!engineHasCallMicrophone(old), !replaceEngine() { return false }' in cap442
             and 'return ownMicrophone && Self.inputDevice(of: engine) == wanted' in cap442
             and 'MacMicrophoneNotice(call: recorder.startedAsCall)' in notes442,
             '4.48.3: the Mac\'s own microphone is set again when the microphone restarts during a call or after a pause, and the warning under a call follows the call\'s microphone after "Carry on with the microphone only"')
static_check('if heardDevice != output { watched.append((heardDevice, kAudioDevicePropertyNominalSampleRate)) }' in _tap4483
             and 'Self.nominalRate(heardDevice) != startedHeardRate || (Self.tapFormat(tap)?.mSampleRate ?? 0) != startedOwnTapRate { rebuild() }' in _tap4483
             and 'guard !stopped, AudioHardwareCreateAggregateDevice(' in _tap4483 and _tap4483.count('guard !stopped else { return false }') >= 2,
             '4.48.3: the headset\'s own rate and the tap\'s are watched when the clock is the built-in output, and Stop is looked at between the calls that can wait')
static_check('let output = Self.clockDevice()' in swift_func(_tap4483, 'private func startAggregate() -> Bool {')
             and 'RecordingRules.isBluetooth(transport: transport) else { return output }' in _tap4483 and 'return builtInOutputDevice() ?? output' in _tap4483
             and 'guard !stopped, AudioDeviceStart(device, proc) == noErr else { return false }' in _tap4483,
             '4.48.3: the call\'s private sound device takes its clock from the Mac\'s built-in output when the default output is Bluetooth, and is not started once the recording stopped')
_stop4483 = swift_func(_tap4483, 'func stop() {')
_retry4483 = swift_func(_tap4483, 'func retryNow() {')
static_check(_stop4483.index('stoppedFlag = true') < _stop4483.index('queue.async') and 'private var stopped: Bool { flags.lock(); defer { flags.unlock() }; return stoppedFlag }' in _tap4483
             and _retry4483.index('retryRound += 1') < _retry4483.index('queue.async') and 'guard !stopped, latest else { return }' in _retry4483,
             '4.48.3: Stop and the latest Try again are marked at once, so work queued behind a sound service that is not answering is skipped')
_sug4483 = swift_func(notes442, 'private func suggestHoursForTrack(_ track: Int) async {')
_kt4483 = (root / 'android/app/src/main/java/org/casemanagement/app/ui/ClientsScreen.kt').read_text()
static_check('guard draftedRecording, track > 0, track != hoursTrackAsked, sessionId == nil,' in _sug4483
             and 'api.call("session_hours_suggest", query: [' in _sug4483 and 'guard attachTrackId == track else { return }' in _sug4483
             and 'guard hoursDraft == nil else { return }' in _sug4483 and len(re.findall(r'\bannounce\(', _sug4483)) == 3
             and 'if attachTrackId == track { hoursTrackAsked = askedBefore }' in _sug4483 and 'announce(SessionUpdateRules.hoursNotSuggested)' in _sug4483
             and '.onValueChange(of: attachTrackId) { track in' in notes442
             and 'if updatesOffered, fromRecording, sessionId == nil, attachTrackId == 0, activeTracks.count == 1 {' in notes442
             and 'draftedRecording = updatesOffered && fromRecording && sessionId == nil' in notes442
             and 'defer { if autoTrack > 0, !draftApplied, attachTrackId == autoTrack { attachTrackId = 0; hoursTrackAsked = askedBefore } }' in notes442,
             '4.48.3 iPhone and Mac: a recording\'s note drafted with no track takes the client\'s only active track (given back if no draft arrives), and a track chosen after the draft asks the server for the recording\'s hours')
static_check('androidx.compose.runtime.LaunchedEffect(noteTrack) {' in _kt4483 and 'api.call("session_hours_suggest", mapOf("track_id" to track.toString()' in _kt4483
             and 'if (!draftedRecording || track <= 0 || track == hoursTrackAsked || forSession || id == null) return@LaunchedEffect' in _kt4483
             and 'if (hoursRows.isNotEmpty()) return@LaunchedEffect' in _kt4483 and 'notice = org.casemanagement.app.SessionUpdateRules.HOURS_NOT_SUGGESTED' in _kt4483
             and 'val onlyTrack = (tracks.data ?: emptyList()).singleOrNull()' in _kt4483
             and 'draftedRecording = mode == "new" && fromRecording != null && !forSession' in _kt4483
             and 'if (autoTrack > 0 && !draftApplied && noteTrack == autoTrack) { noteTrack = 0; hoursTrackAsked = askedBefore }' in _kt4483,
             '4.48.3 Android: the same: the only active track is taken, and a track chosen after the draft asks for the recording\'s hours')
_app4483 = (ios442 / 'Sources' / 'CaseManagementApp.swift').read_text()
_track4483 = (ios442 / 'Sources' / 'TrackDetailView.swift').read_text()
_helpers4483 = (root / 'android/app/src/main/java/org/casemanagement/app/ui/V435Helpers.kt').read_text()
static_check('"Hours logged: %.2f of %.2f authorized, %.2f remaining."' in _app4483 and '"Hours logged: %.2f. No authorization entered."' in _app4483
             and 'Authorization usage' not in _app4483
             and 'said += " " + ClientParity.hoursEntryPlace' in (ios442 / 'Sources' / 'LogHoursView.swift').read_text()
             and 'static let hoursEntryPlace = "The entry is on the track\'s page, under Hours logged."' in (ios442 / 'Sources' / 'Parity445Clients.swift').read_text()
             and 'const val HOURS_ENTRY_PLACE = "The entry is on the track\'s page, under Hours logged."' in _helpers4483
             and '"Hours logged: ${hoursText(worked)} of ${hoursText(auth)} authorized"' in _kt4483 and '"Hours logged: ${hoursText(worked)}. No authorization entered."' in _kt4483,
             '4.48.3: a track\'s row on the client\'s page says "Hours logged" in words on every app, and logging hours says where the entry is')
static_check('if !workLogsLoaded && workLogsFailed {' in _track4483 and 'Text("The hours logged could not be loaded.")' in _track4483
             and '.accessibilityLabel("Try again: load the hours logged")' in _track4483
             and 'workLogsFailed = true' in swift_func(_track4483, 'private func loadWorkLogs() async {'),
             '4.48.3 iPhone and Mac: hours that could not be loaded are said in the Hours logged section, with Try again (as Android)')
static_check("'session_hours_suggest' => 'clients'" in api_php and 'session_update_hours_suggest($tcid, $tid,' in api_case('session_hours_suggest'),
             '4.48.3: session_hours_suggest needs the clients permission and the track\'s client, and uses the generator\'s own rule')
# 4.49.0 (the 2026-12-31 audit, section 2), iPhone and Mac.
_s449 = {p.name: p.read_text() for p in sorted((root / 'ios/Sources').glob('*.swift'))}
_note449 = between(_s449['ClientsView.swift'], 'struct AddNoteSheet: View {', '\n// MARK: - Parity helpers')
_save449 = swift_func(_note449, 'private func saveDraft() {')
_restore449 = swift_func(_note449, 'private func restoreDraft() {')
static_check('if !updates.isEmpty { fields[SessionUpdateRules.draftField] = updates }' in _save449
             and _save449.index('fields[SessionUpdateRules.draftField] = updates') < _save449.index('DraftStore.save(fields, key: draftKey, owner: api.userId)')
             and 'SessionUpdateRules.restored(draft[SessionUpdateRules.draftField])' in _restore449
             and 'let sameRecording = kept.recordingId != nil && attached?.id == kept.recordingId' in _restore449
             and _restore449.index('hoursTrackAsked = kept.hoursTrackAsked') < _restore449.index('attachTrackId = kept.trackId')
             and 'announceAfterDismiss("Your unsaved note for this client was restored." + alsoRestored)' in _restore449
             and all('.onValueChange(of: %s) { _ in saveDraft() }' % v in _note449 for v in ('goalUpdates', 'genTasks', 'hoursDraft', 'hoursNote', 'attachTrackId'))
             and 'if editNote == nil { DraftStore.clear(key: draftKey, owner: api.userId) }' in _note449,
             '4.49.0 (audit 6): the reviewed goal progress, follow-up tasks and suggested hours are kept in the note\'s own draft file (the same 14 days and protection), put back with it, said, and removed with it')
_hours449 = _s449['LogHoursView.swift']
static_check('@State private var hoursText = ""' in _hours449 and 'hoursText = "1"' not in _hours449
             and 'showFormError("Enter the hours worked, or write a session note to save the note on its own.", in: &error, field: "Hours")' in _hours449
             and _hours449.count('hoursText = ""      // 4.49.0') == 2,
             '4.49.0 (audit 7): Log hours opens with the hours blank, starts blank again after an entry, and blank hours with no note are refused on the Hours field')
_move449 = swift_decl(_s449['ScheduleView.swift'], 'struct MoveSessionSheet: View')
static_check('let s = APIDate.parseDateTimeCentral(session.startAt) ?? Date()' in _move449
             and 'let e = APIDate.parseDateTimeCentral(session.endAt) ?? s.addingTimeInterval(3600)' in _move449
             and '"start_at": APIDate.dayCentral(start) + " " + APIDate.timeCentral(start)' in _move449 and 'DateFormatter()' not in _move449
             and '"date": APIDate.dayCentral(date),\n                "time": APIDate.timeCentral(date),' in _s449['ScheduleView.swift'],
             '4.49.0 (audit 8): Move session reads and sends the time in the site\'s zone, exactly as Schedule a session does')
static_check('@State private var date = APIDate.todayCentral' in _hours449
             and 'static var todayCentral: Date { parseDay(dayCentral(Date())) ?? Date() }' in _s449['CaseManagementApp.swift']
             and 'day <= APIDate.dayCentral(Date()) {\n            date = saved' in _hours449,
             '4.49.0 (audit 10): Log hours starts on today in the site\'s time zone, and a restored entry is checked against that day')
_edit449 = _s449['ClientEditSheet.swift']
_zones449 = re.findall(r"'((?:America|Pacific)/[A-Za-z_]+)' => '([^']+)'", between(php('inc/agencies.php'), 'const US_TIME_ZONES = [', '];'))
static_check(len(_zones449) == 10 and all('("%s", "%s"),' % z in between(_edit449, 'let usTimeZones: [(id: String, name: String)] = [', '\n]\n') for z in _zones449)
             and between(_edit449, 'let usTimeZones: [(id: String, name: String)] = [', '\n]\n').count('("') == 10
             and 'let usTimeZoneNone = "The state\'s usual zone, or the office\'s"' in _edit449
             and "kv_options(US_TIME_ZONES, html_entity_decode($v('time_zone'), ENT_QUOTES), 'The state\\'s usual zone, or the office\\'s')" in php('client_edit.php')
             and 'Picker("Time zone for the client\'s emails and portal", selection: $clientZone) {' in _edit449
             and '<label for="time_zone">Time zone for the client\'s emails and portal</label>' in php('client_edit.php')
             and 'if clientZone != (base?.timeZone ?? "") { body["time_zone"] = clientZone }' in _edit449
             and 'if usState.isEmpty && clientZone != (base?.timeZone ?? "") {' in _edit449
             and 'take(&clientZone, old.timeZone ?? "", now.timeZone ?? "")' in _edit449
             and "array_key_exists('time_zone', $input) ? us_zone(" in api_case('save_client'),
             '4.49.0 (audit 11): the client\'s time zone is set in the client form with the website\'s own name and choices, a plain picker, sent only when changed and with the state')
_rec449 = _s449['SessionRecording.swift']
_begin449 = swift_func(_rec449, 'func begin(_ newMeta: RecordingMeta, spokenNotice: Bool) throws {')
_route449 = swift_func(_rec449, 'private func routeChanged() {')
static_check('static let options: AVAudioSession.CategoryOptions = [.allowBluetoothA2DP, .defaultToSpeaker]' in _rec449
             and 'try session.setCategory(.playAndRecord, mode: .default, options: PhoneMicrophone.options)' in _begin449
             and 'allowBluetoothHFP' not in _rec449 and '[.allowBluetooth,' not in _rec449 and 'duckOthers' not in _rec449 and '.voiceChat' not in _rec449
             and 'microphoneUID = PhoneMicrophone.input(session)?.uid' in _begin449
             and 'center.addObserver(forName: AVAudioSession.routeChangeNotification' in _rec449
             and 'guard now.uid != microphoneUID else { return }' in _route449
             and len(re.findall(r'\bannounce(?:Queued)?\(', _route449)) == 1
             and 'announceQueued(RecordingRules.microphoneChangedMessage(now.name, bluetooth: false))' in _route449
             and '"Microphone: \\(own). The iPhone\'s own microphone is used so the sound in \\(headset) stays at full quality."' in _rec449
             and 'defer { try? session.setCategory(before.0, mode: before.1, options: before.2) }' in swift_func(_rec449, 'static func consentLine() -> String {')
             and 'phoneMicrophoneLine = PhoneMicrophone.consentLine()' in swift_func(_note449, 'private func prepareToRecord() async {')
             and 'return phoneMicrophoneLine.isEmpty ? "" : " " + phoneMicrophoneLine' in _note449,
             '4.49.0 (audit 12, 19): the iPhone records with its own microphone, never a Bluetooth headset\'s hands-free one (sound still plays to the headset), with no voice processing and nothing ducked; the consent question names the microphone and a change while recording is said once')
_comma449 = [n for n, t in _s449.items() if 'replacingOccurrences(of: ",", with: ".")' in t]
static_check(_comma449 == [] and 'static let commaSentence = "Use a period for decimals, for example 12.50."' in _s449['CaseManagementApp.swift']
             and 'guard let text = TypedNumber.plain(raw) else { return nil }' in swift_decl(_s449['CaseManagementApp.swift'], 'func checkedAmount(')
             and _hours449.count('TypedNumber.commaProblem(') == 2 and 'guard let text = TypedNumber.plain(raw), text.range(of:' in _hours449
             and _s449['ScheduleView.swift'].count('TypedNumber.commaProblem(') == 4 and _s449['TrackDetailView.swift'].count('TypedNumber.commaProblem(') == 5
             and _s449['ContractsView.swift'].count('TypedNumber.commaProblem(moneyInput(amount)') == 3
             and 'TypedNumber.commaProblem(moneyInput(cost), field: "Estimated cost")' in _s449['BookingsView.swift']
             and 'TypedNumber.commaProblem(moneyInput(value), field: what)' in _edit449
             and 'period or comma' not in ''.join(_s449.values()),
             '4.49.0 (audit 25): no number box reads a comma as the decimal mark any more; a comma that is not a thousands separator is refused in one sentence on its field (%s)' % _comma449)
_acct449 = _s449['AccountView.swift']
_kt449 = (root / 'android/app/src/main/java/org/casemanagement/app/Parsing.kt').read_text()
static_check('if let limits = api.sessionLimits {' in _acct449 and 'Text("Staying signed in")' in _acct449
             and 'Text(limits.words(admin: api.showsAdministration))' in _acct449
             and between(_acct449, 'if let limits = api.sessionLimits {', '.accessibilityElement(children: .combine)').count('Text(') == 2
             and 'sessionLimits = me.sessionLimits.flatMap { $0.known ? $0 : nil }' in _s449['API.swift']
             and 'sessionLimits = nil' in _s449['API.swift'] and "'session_limits' => ['app_idle_minutes' =>" in api_php
             and all(s in _s449['API.swift'] and s in _kt449 for s in (
                 '"After that you sign in again; your open screens, what you typed and anything waiting to send are kept."',
                 ' at most."', '"This app stays signed in until it has not been used for ', '"A sign-in code works for ', '"The website signs you out after ',
                 '"Confirming it is you for an administration change lasts ')),
             '4.49.0 (audit 27): My account on the iPhone and the Mac has the Android app\'s "Staying signed in" row, one stop, in the same sentences, from me.session_limits')
_su449 = _s449['SessionUpdates.swift']
_run449 = 'import Foundation\n' + '\n'.join([
    swift_decl(_s449['CaseManagementApp.swift'], 'enum TypedNumber'), swift_decl(_s449['CaseManagementApp.swift'], 'func checkedAmount('),
    swift_decl(_s449['CaseManagementApp.swift'], 'func amountFormatMessage('), swift_decl(_s449['API.swift'], 'struct SessionLimits:'),
    _su449[_su449.index('// MARK: - Models and rules (Foundation only)'):_su449.index('// MARK: - Note form rows')],
]) + r'''
func check(_ ok: Bool, _ label: String) { if !ok { print("FAIL: " + label); exit(1) }; print("PASS: " + label) }
check(TypedNumber.plain("1,000") == "1000" && TypedNumber.plain("1,000.50") == "1000.50" && TypedNumber.plain("1,234,567") == "1234567"
      && TypedNumber.plain(" 12.5 ") == "12.5" && TypedNumber.plain("") == "" && TypedNumber.plain("abc") == "abc"
      && ["12,50", "1,5", "1,00", "1,0000", ",5", "1,000,5", "1.000,50", "1,2,3", "1000,000", "1,000,"].allSatisfy { TypedNumber.plain($0) == nil },
      "a comma is a thousands separator only, between groups of exactly three digits; any other comma is refused")
check(checkedAmount("1,000", maxWholeDigits: 4) == "1000" && checkedAmount("1,250.5") == "1250.5" && checkedAmount("12.50") == "12.50" && checkedAmount("") == ""
      && checkedAmount("12,50") == nil && checkedAmount("1,5") == nil && checkedAmount("12345", maxWholeDigits: 4) == nil
      && amountFormatMessage("Cost", typed: "12,50") == "Cost: Use a period for decimals, for example 12.50."
      && amountFormatMessage("Cost", typed: "abc").hasPrefix("Cost: enter the amount in digits") && !amountFormatMessage("Cost", typed: "abc").contains("comma")
      && TypedNumber.commaProblem("1,5", field: "Hours") == "Hours: Use a period for decimals, for example 12.50." && TypedNumber.commaProblem("1,000", field: "Miles") == nil,
      "money and miles: 1,000 is 1000 and 12,50 is refused with the one sentence, named with its field")
check(SessionUpdateRules.hours("1,5") == nil && SessionUpdateRules.hours("1.5") == 1.5
      && SessionUpdateRules.problem(goals: [], hours: SessionHoursDraft(hoursText: "1,5", description: "x", date: ""))?.message == "Hours worked: Use a period for decimals, for example 12.50."
      && SessionUpdateRules.problem(goals: [], hours: SessionHoursDraft(hoursText: "1,5", description: "x", date: ""))?.field == "Hours worked",
      "a note's suggested hours follow the same rule")
let decoder = JSONDecoder(); decoder.keyDecodingStrategy = .convertFromSnakeCase
let limits = try! decoder.decode(SessionLimits.self, from: Data(#"{"app_idle_minutes":43200,"app_max_minutes":129600,"website_idle_minutes":30,"sign_in_code_minutes":10,"admin_proof_minutes":10}"#.utf8))
let none = try! decoder.decode(SessionLimits.self, from: Data("{}".utf8))
let staff = "This app stays signed in until it has not been used for 30 days, and for 90 days at most. After that you sign in again; your open screens, what you typed and anything waiting to send are kept. The website signs you out after 30 minutes without use. A sign-in code works for 10 minutes."
check(limits.known && !none.known && limits.words(admin: false) == staff
      && limits.words(admin: true) == staff + " Confirming it is you for an administration change lasts 10 minutes."
      && SessionLimits.minutesWords(1440) == "1 day" && SessionLimits.minutesWords(60) == "1 hour" && SessionLimits.minutesWords(720) == "12 hours"
      && SessionLimits.minutesWords(90) == "90 minutes" && SessionLimits.minutesWords(1) == "1 minute",
      "how long a sign-in lasts is said in the Android app's sentences; a server that does not say gets no row")
let wire = JSONDecoder(); wire.keyDecodingStrategy = .convertFromSnakeCase
struct Drafts: Decodable { let goalUpdates: [GenGoalUpdate]; let tasks: [GenTask] }
let drafts = try! wire.decode(Drafts.self, from: Data(#"{"goal_updates":[{"goal_id":7,"goal":"Read a web page by headings","track":"Screen reader training","current_status":"In Progress","current_pct":40,"status":"In Progress","progress_pct":60,"note":"Found every heading."}],"tasks":[{"title":"Send the keystroke sheet","due":"2026-12-18"}]}"#.utf8))
var goals = drafts.goalUpdates; goals[0].pctText = "65"; goals[0].status = "Achieved"; goals[0].note = "Reviewed."
var tasks = drafts.tasks; tasks[0].include = false
let hoursKept = SessionHoursDraft(include: false, hoursText: "1.25", description: "Practised headings.", date: "2026-12-10")
let text = SessionUpdateRules.kept(goals: goals, tasks: tasks, hours: hoursKept, hoursNote: nil, trackId: 3, hoursTrackAsked: 3, draftedRecording: true, recordingId: "rec-1")
let back = SessionUpdateRules.restored(text)
check(back?.goalUpdates.first?.goalId == 7 && back?.goalUpdates.first?.pctText == "65" && back?.goalUpdates.first?.status == "Achieved" && back?.goalUpdates.first?.note == "Reviewed."
      && back?.goalUpdates.first?.currentPct == 40 && back?.goalUpdates.first?.currentStatus == "In Progress" && back?.goalUpdates.first?.include == true
      && back?.genTasks.first?.title == "Send the keystroke sheet" && back?.genTasks.first?.due == "2026-12-18" && back?.genTasks.first?.include == false
      && back?.hoursDraft == hoursKept && back?.trackId == 3 && back?.hoursTrackAsked == 3 && back?.draftedRecording == true && back?.recordingId == "rec-1"
      && SessionUpdateRules.signature(goals: back!.goalUpdates, tasks: back!.genTasks, hours: back!.hoursDraft) == SessionUpdateRules.signature(goals: goals, tasks: tasks, hours: hoursKept),
      "the reviewed goal progress, tasks and hours come back from a note's draft as they were left, switched-off rows too")
check(SessionUpdateRules.kept(goals: [], tasks: [], hours: nil, hoursNote: " ", trackId: 3, hoursTrackAsked: 0, draftedRecording: false, recordingId: nil) == ""
      && SessionUpdateRules.restored(SessionUpdateRules.kept(goals: [], tasks: [], hours: nil, hoursNote: "Hours are already logged.", trackId: 0, hoursTrackAsked: 0, draftedRecording: true, recordingId: "r"))?.hoursNote == "Hours are already logged."
      && SessionUpdateRules.restored(nil) == nil && SessionUpdateRules.restored("") == nil && SessionUpdateRules.restored("not json") == nil
      && SessionUpdateRules.restoredWords(goals: 2, tasks: 1, hours: true) == " Also restored: goal progress, follow-up tasks and suggested hours."
      && SessionUpdateRules.restoredWords(goals: 1, tasks: 0, hours: true) == " Also restored: goal progress and suggested hours."
      && SessionUpdateRules.restoredWords(goals: 0, tasks: 3, hours: false) == " Also restored: follow-up tasks." && SessionUpdateRules.restoredWords(goals: 0, tasks: 0, hours: false) == "",
      "nothing drafted keeps nothing; an unreadable draft restores nothing; what came back with the note is named")
'''
with tempfile.TemporaryDirectory(prefix='cms-449-') as _tmp449:
    (Path(_tmp449) / 'main.swift').write_text(_run449)
    subprocess.run(['swiftc', '-module-cache-path', str(Path(_tmp449) / 'm'), str(Path(_tmp449) / 'main.swift'), '-o', str(Path(_tmp449) / 't')], check=True)
    _ran449 = subprocess.run([str(Path(_tmp449) / 't')], capture_output=True, text=True)
    print(_ran449.stdout, end='')
    static_check(_ran449.returncode == 0 and _ran449.stdout.count('PASS: ') == 6,
                 '4.49.0: the comma rule, the sign-in sentences and the drafts kept with a note, run as the app runs them')
# 4.49.0: website pages in the iPhone and Mac apps (inc/api_pages.php), the label scanner, and the batch 1 follow-ups.
_pg = {p.name: p.read_text() for p in sorted((root / 'ios/Sources').glob('*.swift'))}
_pgmac = (root / 'ios/Mac/MacApp.swift').read_text()
_pgmodel, _pgapi, _pgviews, _pgweb = _pg['AdminModel.swift'], _pg['AdminAPI.swift'], _pg['AdminViews.swift'], _pg['WebsitePages.swift']
_pgsender = swift_func(_pgapi, 'func admin(_ action: String')
static_check('static let actions: Set<String> = ["pages", "page_read", "page_save"]' in _pgmodel
             and 'let isPage = PageRules.actions.contains(action)' in _pgsender and 'guard action.hasPrefix("admin_") || isPage, var parts' in _pgsender
             and '(data, response, file) = try await API.pageAnswer(for: request)' in _pgsender and _pgsender.count('API.pageAnswer(for: request)') == 1
             and _pgsender.count('file?.discard()') == 2
             and _pgsender.index('if let file {') < _pgsender.index('JSONSerialization.jsonObject(with: data)')
             and 'message: file.problem, fileLost: true)' in _pgsender
             and sum(t.count('"page_read"') for n, t in _pg.items() if n != 'AdminModel.swift') == 3
             and sum(t.count('"page_save"') for n, t in _pg.items() if n != 'AdminModel.swift') == 1
             and sum(t.count('api.admin("pages")') for t in _pg.values()) == 1
             and not [n for n, t in _pg.items() if n not in ('AdminAPI.swift', 'WebsitePages.swift') and 'pageAnswer(' in t],
             '4.49.0 pages: pages, page_read and page_save go through the one administration sender (sent once, never queued, never kept, the proof id in its one header), and a file answer is taken before anything is read as JSON')
_pganswer = swift_func(_pgweb, 'nonisolated static func pageAnswer(for request: URLRequest)')
static_check('try await API.session.bytes(for: request)' in _pganswer
             and _pganswer.index('PageRules.isFile(status:') < _pganswer.index('for try await byte in bytes')
             and 'PreviewStore.directory.appendingPathComponent(UUID().uuidString, isDirectory: true)' in _pganswer
             and 'FileProtectionType.completeUnlessOpen' in _pganswer and '[.protectionKey: FileProtectionType.complete]' in _pganswer
             and _pganswer.count('try? FileManager.default.removeItem(at: folder)') == 2
             and 'problem: cut ? PageRules.fileCutShort : PageRules.fileNotKept' in _pganswer
             and 'UserDefaults' not in _pgweb and 'OfflineCache' not in _pgweb and 'DraftStore' not in _pgweb and 'callCached' not in _pgweb and 'enqueue(' not in _pgweb
             and 'print(' not in _pgweb and 'NSLog' not in _pgweb and '.accessibilityHint(' not in _pgweb,
             '4.49.0 pages: a file is decided by its headers, written as it arrives to the protected temporary folder documents are opened from, removed when it cannot be kept, and nothing else of a page is written anywhere')
_pgoffer = swift_func(_pgweb, 'func offer(_ file: AdminFileAnswer) {')
_pgcore = swift_decl(_pgweb, 'private struct WebsitePagesCore: ViewModifier')
static_check('previewURL = file.url' in _pgoffer and _pgoffer.count('A11y.announce(said, queued: true)') == 1 and 'let said = PageRules.downloaded(file.name)' in _pgoffer
             and 'static func downloaded(_ name: String) -> String { "Downloaded \\(name)." }' in _pgmodel
             and '.quickLookPreview($pages.previewURL)' in _pgcore and 'if url == nil { pages.removePreview() }' in _pgcore
             and 'try? FileManager.default.removeItem(at: folder)' in swift_func(_pgweb, 'func removePreview() {')
             and 'if nowLocked { PageHandOff.drop() }' in _pgweb
             and 'AdminRouteScreen(route: route).environment(\\.adminViaPages, true)' in _pgcore,
             '4.49.0 pages: a file is offered as a downloaded document is (the system preview), said once as "Downloaded NAME.", and removed when the preview closes; a page read for a screen is dropped when the app locks')
_pgsection = swift_decl(_pgviews, '@MainActor final class AdminSectionModel: ObservableObject')
_pgload = swift_func(_pgsection, 'func load(_ api: API, keepNotice: Bool = false')
_pgsend = swift_func(_pgsection, 'private func send(_ p: AdminPendingSave, _ body: [String: Any], api: API) {')
_pgpress = swift_func(_pgsection, 'func press(')
static_check('if let id = handOff, let held = PageHandOff.take(id) {' in _pgload
             and 'answer = await api.admin("admin_section", body: AdminRules.readBody(section: section, query: query))' in _pgload
             and 'answer = await api.admin("page_read", body: PageRules.readBody(page: section, query: query, part: part), wait: PageRules.wait)' in _pgload
             and 'if let was { (section, query) = (was.section, was.query) }' in _pgload
             and 'if family == .page, AdminJSON.bool(answer.reply, "website_only") {' in _pgload
             and '? await api.admin("admin_save", body: body, wait: AdminRules.saveWait(section: form.section))' in _pgsend
             and ': await api.admin("page_save", body: PageRules.saveBody(body, asAdmin: form.drawnAsAdmin), wait: PageRules.wait)' in _pgsend
             and 'let toAdmin = family == .admin || form.toAdmin' in _pgsend
             and _pgsend.index('if answer.file != nil || answer.fileLost {') < _pgsend.index('await ended(AdminRules.outcome(')
             and 'Task { await load(api, afterFilter: true, fileRevertsTo: was) }' in _pgpress
             and 'if family == .page, form.toAdmin, !form.section.isEmpty {' in _pgpress
             and 'notice = message.isEmpty ? nil : message' in _pgsection and 'landOnTop: message.isEmpty' in _pgsection
             and 'if next.toAdmin { family = .admin }' in _pgsection
             and 'let said = (r["message"] as? String) == "" ? "" : (AdminJSON.str(r, "message") ?? "Done.")' in _pgmodel
             and 'case .page(let id, let query, let anchor, let part, let handOff):\n            AdminSectionView(section: id, query: query, anchor: anchor, family: .page, part: part, handOff: handOff)' in _pgviews
             and _pgviews.count('struct AdminSectionView: View') == 1 and 'struct AdminSectionView' not in _pgweb and 'AdminFieldView' not in _pgweb,
             '4.49.0 pages: the one administration screen draws a website page too (not a copy): read with page_read or from the answer already read for it, saved with page_save and its as_admin, a GET form read in place, a file never replacing the page, an empty message said as nothing, and next followed')
_pgfollow = swift_func(_pgsection, 'func follow(page id: String')
_pglink = swift_func(_pgviews, '@ViewBuilder private func pageLinkRow(_ link: AdminLink, line: String) -> some View {')
static_check('api.admin("page_read", body: PageRules.readBody(page: id, query: query), wait: PageRules.wait)' in _pgfollow
             and 'pages?.push(.page(id: id, query: query, anchor: anchor, part: nil, handOff: PageHandOff.keep(answer)))' in _pgfollow
             and 'if locked { fail(nil, PageRules.lockedMeanwhile) }' in _pgfollow and 'took(file)' in _pgfollow
             and 'switch PageRules.target(link, mayOpenRecords: api.can("clients")) {' in _pglink
             and 'AdminOpenLink(route: .section(id: section, query: query, anchor: anchor))' in _pglink
             and 'AdminOpenLink(route: .client(id))' in _pglink and 'AdminOpenLink(route: .track(id))' in _pglink
             and 'model.open(workflowURL(PageRules.trackPath(id))?.absoluteString, with: openURL)' in _pglink
             and 'if model.family == .page { pageLinkRow(link, line: line.id) } else { linkRow(link) }' in _pgviews
             and 'case .client(let id):\n            ClientDetailView(clientId: id)' in _pgviews
             and 'case .track(let id):\n            WebsiteTrackScreen(trackId: id)' in _pgviews
             and 'if viaPages { OpenButton(value: WebsiteRoute(route: route)) { label() } } else { OpenButton(value: route) { label() } }' in _pgviews
             and 'content.navigationDestination(for: WebsiteRoute.self) { value in\n                AdminRouteScreen(route: value.route)' in _pg['MacNavigation.swift'],
             '4.49.0 pages: a link to another page is asked for once and pushed with its answer (a file is offered in place), an administration link opens the administration screen, and client and track links open the app\'s own screens; on the Mac every stack can open them')
_pgview = swift_decl(_pgviews, 'struct AdminSectionView: View')
static_check('static let confirmParts = "Confirm it is you to see the administrator parts of this page"' in _pgmodel
             and _pgview.count('PageRules.confirmParts') == 1 and 'if model.offersAdminParts {\n                    Button { model.askProofForParts() } label: {' in _pgview
             and 'var offersAdminParts: Bool { family == .page && page?.adminParts == true }' in _pgsection
             and 'proofRequest = AdminProofRequest(why: PageRules.partsWhy(proof: proof, device: Platform.deviceWord), proof: proof, startAtCode: waiting)' in _pgsection
             and 'if partsProof {\n                partsProof = false\n                pending = nil\n                Task { await readWithParts(api) }\n                return' in _pgsection
             and 'if page?.asAdmin == true {\n            notice = PageRules.partsShown' in _pgsection
             and 'toAdmin: AdminJSON.str(o, "family") == "admin", drawnAsAdmin: asAdmin)' in _pgmodel
             and '.websitePages(pages)' in _pgview and 'model.pages = pages' in _pgview,
             '4.49.0 pages: an administrator who has not just confirmed it is them gets the one button "Confirm it is you to see the administrator parts of this page", which runs the proof and reads the page again; a form drawn with those powers says so when it is sent')
_pglist = swift_decl(_pgweb, 'struct WebsitePagesView: View')
_pgdash = _pg['DashboardView.swift']
static_check('OpeningList(WebsiteRoute.self) {' in _pglist and 'PageRules.groups(pages)' in _pglist and 'if pages.isEmpty { Text(PageRules.noPages) }' in _pglist
             and 'HeadedSection(' in _pglist and 'if !page.summary.isEmpty { Text(page.summary).font(.callout) }' in _pglist
             and '.navigationTitle(PageRules.menuTitle)' in _pglist and 'await api.admin("pages")' in _pglist
             and 'static let menuTitle = "Reports, billing and more"' in _pgmodel and 'static let menuHint = "Website pages in the app"' in _pgmodel
             and 'static let noPages = "No more pages are available to your account."' in _pgmodel
             and 'static let groupOrder = ["Billing", "Reports", "Libraries", "Equipment", "Scheduling", "People", "Administration"]' in _pgmodel
             and 'if api.serverAtLeast(4, 49) {\n                        MoreToolLink(title: PageRules.menuTitle, subtitle: PageRules.menuHint, systemImage: "doc.richtext") { WebsitePagesView() }.onMac("websitePages")' in _pgdash
             and _pgdash.index('WebsitePagesView()') < _pgdash.index('AdminHomeView()')
             and 'case .websitePages: return api.serverAtLeast(4, 49)' in _pgmac and 'case .websitePages: WebsitePagesView()' in _pgmac
             and 'if api.serverAtLeast(4, 49) { sectionRow(PageRules.menuTitle, "doc.richtext", .websitePages, hint: PageRules.menuHint) }' in _pgmac
             and 'Button(PageRules.menuTitle) { MacActions.shared.request(.section(.websitePages)) }.disabled(!canSwitch)' in _pgmac
             and '.aiTools, .websitePages, .search, .account, .administration]' in _pgmac,
             '4.49.0 pages: "Reports, billing and more" (Website pages in the app) is offered to everyone on a 4.49 server, on the iPhone\'s More list and in the Mac\'s sidebar and Go menu, and lists the pages under the server\'s groups')
_pgclient = swift_decl(_pg['ClientsView.swift'], 'struct ClientDetailView: View')
_pginv = swift_decl(_pg['InvoicesView.swift'], 'struct InvoicesView: View')
_pgequip = swift_decl(_pg['EquipmentView.swift'], 'struct EquipmentView: View')
_pgtrack, _pgeval = _pg['TrackDetailView.swift'], _pg['EvalReportView.swift']
static_check('func offersPage(_ permission: String?) -> Bool {\n        serverAtLeast(4, 49) && (permission.map { can($0) } ?? true)' in _pgweb
             and 'if offlineSince == nil && api.offersPage("clients") {' in _pgclient
             and 'WebsitePageLink(title: "Download the client\'s file (ZIP)", systemImage: "arrow.down.doc",\n                                        page: "client_export", query: ["id": String(clientId)])' in _pgclient
             and 'if api.showsAdministration {\n                            WebsitePageLink(title: "Administrator steps for this record (legal hold, purge)", systemImage: "lock.doc",\n                                            page: "client", query: ["id": String(clientId)], part: "records-h")' in _pgclient
             and 'if api.offersPage("billing") {\n                Section {\n                    // One invoice was asked for: the page opens on that invoice, as invoices.php?id= does.\n                    WebsitePageLink(title: "Payments, write-off, void and memo (Invoices page)", systemImage: "doc.plaintext", page: "invoices",' in _pginv
             and 'WebsitePageLink(title: "Download the invoice", systemImage: "arrow.down.doc", page: "invoice_pdf",\n                        query: ["invoice": String(inv.id)], spoken: "Download the invoice \\(inv.invoiceNumber)")' in _pginv
             and _pginv.count('if api.offersPage("billing") { invoiceDownload(inv) }') == 2
             and 'if api.offersPage("reports") {\n                        WebsitePageLink(title: "Training progress report", systemImage: "doc.text", page: "report",\n                                        query: ["track": String(track.id)])' in _pgtrack
             and 'if api.offersPage("reports") {\n                        Section {\n                            WebsitePageLink(title: "Download or email the evaluation report", systemImage: "arrow.down.doc",\n                                            page: "eval_report", query: ["assessment": String(assessmentId)])' in _pgeval
             and 'if api.offersPage("equipment") {' in _pgequip
             and 'WebsitePageLink(title: "Import equipment", systemImage: "square.and.arrow.down", page: "equipment_import")' in _pgequip
             and 'WebsitePageLink(title: "QR labels", systemImage: "qrcode", page: "equipment_labels")' in _pgequip
             and 'WebsitePageLink(title: "Equipment page (loan from a scanned label, correct a last service date)",\n                                        systemImage: "shippingbox", page: "equipment")' in _pgequip
             and all(t.count('.websitePages()') == 1 for t in (_pgclient, _pginv, _pgeval, _pgtrack)) and _pgequip.count('.websitePages(pages, steps: true)') == 1
             and "'client_export' =>" in php('inc/api_pages.php') and "'invoice_pdf' =>" in php('inc/api_pages.php') and "'eval_report' =>" in php('inc/api_pages.php')
             and "'equipment_import' =>" in php('inc/api_pages.php') and "'equipment_labels' =>" in php('inc/api_pages.php'),
             '4.49.0 pages: the app\'s own screens offer their website pages, each with the page\'s permission on a 4.49 server: the client\'s file and administrator steps, the Invoices page and an invoice\'s file, the progress report, the evaluation report and the three equipment pages')
_pgscanner = _pgweb[_pgweb.index('// MARK: - The equipment label scanner (iPhone)'):]
_pgscansheet = swift_decl(_pgscanner, 'struct EquipmentLabelScanner: View')
static_check(_pgscanner.startswith('// MARK: - The equipment label scanner (iPhone)\n\n#if os(iOS)\nimport VisionKit') and _pgscanner.rstrip().endswith('#endif')
             and 'DataScannerViewController(recognizedDataTypes: [.barcode(symbologies: [.qr])]' in _pgscanner
             and 'guard DataScannerViewController.isSupported else { return PageRules.scanNotSupported }' in _pgscanner
             and 'if !(await AVCaptureDevice.requestAccess(for: .video)) { return PageRules.scanNoCamera }' in _pgscanner
             and 'if let id = PageRules.scanId(code) {' in _pgscansheet and 'openURL' not in _pgscanner and 'URLSession' not in _pgscanner
             and '.navigationTitle(PageRules.scanTitle)' in _pgscansheet
             and 'ToolbarItem(placement: .cancellationAction) { Button("Cancel") { dismiss() } }' in _pgscansheet
             and 'guard code != lastRefused else { return }' in _pgscansheet
             and 'pages.open(page: "equipment", query: ["scan": String(id)], part: nil, key: key, title: PageRules.scanTitle, api: api)' in _pgscanner
             and '#if os(iOS)\n                        ScanEquipmentLabelRow { scanning = true }\n                        #endif' in _pgequip
             and _pgequip.count('announceAfterDismiss(PageRules.scanRead)') == 1 and 'EquipmentLabelScanner { id in readLabel = id }' in _pgequip
             and 'ScanEquipmentLabelRow.open(item: id, with: pages, api: api)' in _pgequip
             and 'static let scanButton = "Scan an equipment label"' in _pgmodel and 'static let scanRead = "Label read: opening the item."' in _pgmodel
             and 'WebsitePageLink(title: PageRules.equipmentPageInstead, systemImage: "shippingbox", page: "equipment")' in _pgscanner
             and 'The camera reads equipment labels.' in (root / 'ios/project.yml').read_text() and 'The camera reads equipment labels.' in (root / 'ios/Info.plist').read_text()
             and 'NSCameraUsageDescription' not in (root / 'ios/Mac/Info.plist').read_text(),
             '4.49.0 scanner: on the iPhone (Android has its own since 4.49.1), "Scan an equipment label" reads a QR code with the camera, takes nothing from it but the item number of an equipment label, never opens its address, says once that the label was read, and says in words when the camera cannot be used, offering the Equipment page')
_pgrec = _pg['SessionRecording.swift']
static_check('sentenceStart + "Now recording from [^.!?\\\\n]{1,60}[.!?]"' in _pgrec and 'sentenceStart + "The microphone is [^.!?\\\\n]{1,60},? a Bluetooth device[.!?]"' in _pgrec
             and 'private static let sentenceStart = "(?:^|(?<=[.!?]\\\\s{1,3})|(?<=\\\\n))"' in _pgrec
             and 'for pattern in ownPatterns { t = t.replacingOccurrences(of: pattern, with: "", options: [.regularExpression, .caseInsensitive]) }' in swift_func(_pgrec, 'static func removingOwnPhrases(_ text: String) -> String {')
             and 'noMicrophoneSound,\n' in _pgrec and '                             microphoneBack,\n' in _pgrec
             and 'guard let a = APIDate.parseDateTimeCentral(session.startAt), let b = APIDate.parseDateTimeCentral(session.endAt), b > a else { return 0 }' in swift_decl(_pg['ScheduleView.swift'], 'struct CompleteSessionSheet: View'),
             '4.49.0: what the app says about the microphone while recording is taken out of the transcript, device name and all; the scheduled length of a session is read in the site\'s time zone')
_pgrun = r"""
func check(_ ok: Bool, _ label: String) { if !ok { print("FAIL: " + label); exit(1) }; print("PASS: " + label) }
let listed = PageRules.parsePages(["pages": [
    ["id": "equipment_labels", "title": "QR labels", "summary": "Print labels", "group": "Equipment", "admin": false],
    ["id": "audit", "title": "Audit log", "summary": "", "group": "Administration", "admin": true],
    ["id": "invoices", "title": "Invoices", "summary": "Payments and memos", "group": "Billing", "admin": false],
    ["id": "later", "title": "Later", "summary": "", "group": "A later group", "admin": false],
    ["id": "analytics", "title": "Analytics", "summary": "", "group": "Reports", "admin": false],
    ["id": "invoices", "title": "Twice", "summary": "", "group": "Billing", "admin": false],
] as [[String: Any]]])
let grouped = PageRules.groups(listed)
check(listed.count == 5 && grouped.map(\.title) == ["Billing", "Reports", "Equipment", "Administration", "A later group"]
      && grouped[0].pages.map(\.title) == ["Invoices"] && listed[1].admin && !listed[0].admin && PageRules.groups([]).isEmpty
      && PageRules.parsePages(["pages": "x"]).isEmpty,
      "the list of pages is grouped in the contract's order, a later server's group follows, and a page named twice is listed once")
let read = PageRules.readBody(page: "client", query: ["id": "12"], part: "records-h")
let sent = PageRules.saveBody(["section": "equipment_import", "query": ["a": "1"], "post": ["step": "import"], "files": ["csv": ["name": "items.csv"]]], asAdmin: true)
let plain = PageRules.saveBody(["section": "invoices", "query": [String: String](), "post": [String: Any]()], asAdmin: false)
check(read["page"] as? String == "client" && (read["query"] as? [String: String]) == ["id": "12"] && read["part"] as? String == "records-h" && read["section"] == nil
      && PageRules.readBody(page: "invoices", query: [:]).count == 1
      && sent["page"] as? String == "equipment_import" && sent["section"] == nil && sent["as_admin"] as? Bool == true && sent["files"] != nil && sent["post"] != nil
      && plain["as_admin"] == nil && plain["page"] as? String == "invoices",
      "a page is read by its id, query and part, and saved as an administration form is, with page for section, its files, and as_admin only when it was drawn so")
check(PageRules.isFile(status: 200, disposition: "attachment; filename=\"report.csv\"", contentType: "text/csv; charset=utf-8")
      && PageRules.isFile(status: 200, disposition: "inline; filename=\"invoice.html\"", contentType: "text/html")
      && !PageRules.isFile(status: 200, disposition: "attachment; filename=\"a.json\"", contentType: "application/json")
      && !PageRules.isFile(status: 200, disposition: nil, contentType: "text/csv") && !PageRules.isFile(status: 200, disposition: " ", contentType: "text/csv")
      && !PageRules.isFile(status: 403, disposition: "attachment; filename=\"report.csv\"", contentType: "text/csv")
      && PageRules.fileName(disposition: "attachment; filename=\"report.csv\"") == "report.csv"
      && PageRules.fileName(disposition: "attachment; filename=\"x.zip\"; filename*=UTF-8''Caf%C3%A9%20file.zip") == "Café file.zip"
      && PageRules.fileName(disposition: "attachment; filename=\"../../etc/passwd\"") == "passwd"
      && PageRules.fileName(disposition: "attachment; filename=\"C:\\\\Users\\\\x\\\\a.pdf\"") == "a.pdf"
      && PageRules.fileName(disposition: "attachment") == "download" && PageRules.fileName(disposition: "attachment; filename=\"..\"") == "download"
      && PageRules.downloaded("report.csv") == "Downloaded report.csv.",
      "a file answer is known by its Content-Disposition header and a type that is not JSON; its name is a plain name, never a path, never empty")
let reply: [String: Any] = ["ok": true, "title": "Client", "as_admin": true, "admin_parts": false, "blocks": [
    ["type": "heading", "level": 2, "text": "Contact", "anchor": "contact-h"],
    ["type": "link", "label": "Progress report", "section": "report", "query": ["track": "7"]],
    ["type": "link", "label": "Users", "section": "users", "family": "admin", "anchor": "list"],
    ["type": "link", "label": "Ada Example", "section": "client", "query": ["id": "12"], "native": "client", "id": 12],
    ["type": "link", "label": "Screen reader training", "url": "https://cms.example/track.php?id=5", "external": true, "native": "track", "id": 5],
    ["type": "link", "label": "Help", "url": "https://cms.example/help.php", "external": true],
    ["type": "heading", "level": 2, "text": "Record keeping", "anchor": "records-h"],
    ["type": "form", "id": "hold", "section": "client", "method": "post", "query": ["id": "12"], "fields": [], "actions": [["label": "Place a legal hold", "name": "hold", "value": "1", "proof": true]]],
    ["type": "heading", "level": 3, "text": "Purge", "anchor": "purge-h"],
    ["type": "form", "id": "users", "section": "users", "family": "admin", "method": "get", "fields": [], "actions": []],
    ["type": "heading", "level": 2, "text": "Documents", "anchor": "docs-h"],
    ["type": "text", "text": "No documents."],
] as [[String: Any]]]
let page = parseAdminPage(reply, fallbackSection: "client", fallbackQuery: ["id": "12"])
let links = page.blocks.compactMap { block -> AdminLink? in if case .link(let l) = block.item { return l } else { return nil } }
check(links.count == 5
      && PageRules.target(links[0], mayOpenRecords: true) == .page(id: "report", query: ["track": "7"], anchor: nil)
      && PageRules.target(links[1], mayOpenRecords: true) == .admin(section: "users", query: [:], anchor: "list")
      && PageRules.target(links[2], mayOpenRecords: true) == .client(12)
      && PageRules.target(links[2], mayOpenRecords: false) == .page(id: "client", query: ["id": "12"], anchor: nil)
      && PageRules.target(links[3], mayOpenRecords: true) == .track(5) && PageRules.target(links[3], mayOpenRecords: false) == .trackWebsite(5)
      && PageRules.target(links[4], mayOpenRecords: true) == .url("https://cms.example/help.php") && PageRules.trackPath(5) == "track.php?id=5",
      "a link leads to another page, an administration section, the app's own client or track screen (the page or the website without the permission), or a website address")
let part = PageRules.part(page, anchor: "records-h")
let partHeadings = part.blocks.compactMap { block -> String? in if case .heading(_, let t, _) = block.item { return t } else { return nil } }
check(page.asAdmin && !page.adminParts && page.forms.count == 2 && page.forms.allSatisfy { $0.drawnAsAdmin } && !page.forms[0].toAdmin && page.forms[1].toAdmin && page.forms[1].isFilter
      && partHeadings == ["Record keeping", "Purge"] && part.forms.count == 2 && part.asAdmin
      && PageRules.part(page, anchor: "missing").blocks.count == page.blocks.count && PageRules.part(page, anchor: nil).blocks.count == page.blocks.count
      && !parseAdminPage(["ok": true, "blocks": [["type": "form", "id": "f", "section": "invoices", "fields": [], "actions": []]] as [[String: Any]], "as_admin": false, "admin_parts": true]).forms[0].drawnAsAdmin
      && parseAdminPage(["ok": true, "blocks": [[String: Any]](), "as_admin": false, "admin_parts": true]).adminParts,
      "every form of a page drawn with an administrator's powers is stamped so, an administration form is told apart, and a screen opened for one part shows that part only")
func outcome(_ reply: [String: Any]) -> (String, AdminNext?, Bool)? {
    if case .saved(let message, let next, let drawn, _) = AdminRules.outcome(AdminAnswer(status: 200, reply: reply, network: false, message: ""), section: "invoices", query: [:]) { return (message, next, drawn != nil) }
    return nil
}
let quiet = outcome(["ok": true, "message": "", "blocks": [[String: Any]]()])
let moved = outcome(["ok": true, "message": "Saved.", "next": ["section": "users", "query": ["id": "3"], "family": "admin"]])
let usual = outcome(["ok": true])
check(quiet?.0 == "" && quiet?.2 == true && moved?.0 == "Saved." && moved?.1?.toAdmin == true && moved?.1?.section == "users" && usual?.0 == "Done."
      && AdminFamily.page.said("Read this section again from the server") == "Read this page again from the server"
      && AdminFamily.admin.said("Read this section again from the server") == "Read this section again from the server"
      && AdminAnswer(status: 200, reply: [:], network: false, message: "x", fileLost: true).ok == false,
      "an empty message stays empty (nothing of the app's own is said), a missing one is Done., next says when it is an administration section, and a page's sentences say page")
check(PageRules.scanId("https://cms.example/equipment.php?scan=42") == 42 && PageRules.scanId(" http://old.example/cms/equipment.php?scan=7\n") == 7
      && PageRules.scanId("https://cms.example/equipment.php?scan=42&x=1") == 42
      && PageRules.scanId("https://cms.example/equipment.php?scan=") == nil && PageRules.scanId("https://cms.example/equipment.php?scan=4a") == nil
      && PageRules.scanId("https://cms.example/equipment.php?scan=-4") == nil && PageRules.scanId("https://cms.example/equipment.php?scan=0") == nil
      && PageRules.scanId("https://cms.example/equipment.php?scan=1&scan=2") == nil && PageRules.scanId("https://cms.example/equipment.php?id=42") == nil
      && PageRules.scanId("https://cms.example/equipment.php?scan=1234567890") == nil
      && PageRules.scanId("https://cms.example/other.php?scan=42") == nil && PageRules.scanId("https://cms.example/notequipment.php?scan=42") == nil
      && PageRules.scanId("https://cms.example/equipment.php/x?scan=42") == nil
      && PageRules.scanId("javascript:equipment.php?scan=42") == nil && PageRules.scanId("equipment.php?scan=42") == nil
      && PageRules.scanId("42") == nil && PageRules.scanId("") == nil && PageRules.scanId("WIFI:S:net;T:WPA;P:x;;") == nil,
      "an equipment label is a web address whose path ends equipment.php with one numeric scan value; anything else is not a label")
"""
with tempfile.TemporaryDirectory(prefix='cms-449pages-') as _pgtmp:
    (Path(_pgtmp) / 'main.swift').write_text('import Foundation\n' + _pgrun)
    (Path(_pgtmp) / 'AdminModel.swift').write_text(_pgmodel)
    subprocess.run(['swiftc', '-module-cache-path', str(Path(_pgtmp) / 'm'), str(Path(_pgtmp) / 'main.swift'), str(Path(_pgtmp) / 'AdminModel.swift'),
                    '-o', str(Path(_pgtmp) / 't')], check=True)
    _pgran = subprocess.run([str(Path(_pgtmp) / 't')], capture_output=True, text=True)
    print(_pgran.stdout, end='')
    static_check(_pgran.returncode == 0 and _pgran.stdout.count('PASS: ') == 7,
                 '4.49.0 pages: the list, the requests, a file answer, where a link leads, the administrator stamp, an empty message and an equipment label, compiled and run as the apps run them')
# 4.49.0 pages: the app's own parser run over the server's real answers (tests/fixtures/pages449/*.json, each
# {"status": N, "answer": {...}}, made by tests/v449_pages_cases.php from the server's code with made-up data).
_pgfx = r"""
func check(_ ok: Bool, _ label: String) { if !ok { print("FAIL: " + label); exit(1) }; print("PASS: " + label) }
let folder = URL(fileURLWithPath: CommandLine.arguments[1])
/// A fixture as the app receives it: the HTTP status and the server's JSON (AdminAPI fills `message` from `error`).
func fixture(_ name: String) -> (status: Int, reply: [String: Any], answer: AdminAnswer) {
    let whole = (try? JSONSerialization.jsonObject(with: Data(contentsOf: folder.appendingPathComponent(name + ".json")))) as? [String: Any] ?? [:]
    let status = whole["status"] as? Int ?? 0
    let reply = whole["answer"] as? [String: Any] ?? [:]
    var answer = AdminAnswer(status: status, reply: reply, network: false, message: "")
    if !answer.ok { answer.message = AdminJSON.str(reply, "error") ?? "" }
    return (status, reply, answer)
}
func raw(_ reply: [String: Any], _ key: String) -> [[String: Any]] { reply[key] as? [[String: Any]] ?? [] }

// pages: every entry, under its group, with the admin flag.
let listed = fixture("pages")
let sentPages = raw(listed.reply, "pages")
let entries = PageRules.parsePages(listed.reply)
let grouped = PageRules.groups(entries)
check(listed.status == 200 && listed.answer.ok && !sentPages.isEmpty && entries.count == sentPages.count
      && zip(entries, sentPages).allSatisfy { e, p in
          e.id == p["id"] as? String && e.title == p["title"] as? String && e.summary == p["summary"] as? String
              && e.group == p["group"] as? String && e.admin == (p["admin"] as? Bool ?? false) }
      && entries.contains(where: \.admin) && entries.contains(where: { !$0.admin })
      && grouped.map(\.pages.count).reduce(0, +) == entries.count
      && grouped.allSatisfy { g in !g.pages.isEmpty && g.pages.allSatisfy { $0.group == g.title } }
      && grouped.map(\.title) == PageRules.groupOrder.filter { g in entries.contains { $0.group == g } }
      && grouped.first(where: { $0.title == "Administration" })?.pages.allSatisfy(\.admin) == true
      && listed.answer.proof?.proved == false && listed.answer.proof?.codeKind == "email",
      "the server's own list of pages: every entry is kept with its title, summary, group and admin flag, under the groups in the list's order")

// The reads: the title, the blocks, as_admin and admin_parts as the file has them; a button that
// needs proof is marked; a form drawn as an administrator says so when it is sent.
func formsSent(_ reply: [String: Any]) -> [[String: Any]] { raw(reply, "blocks").filter { $0["type"] as? String == "form" } }
func readAgrees(_ name: String) -> AdminPage? {
    let f = fixture(name)
    let page = parseAdminPage(f.reply)
    let sent = formsSent(f.reply)
    guard f.status == 200, f.answer.ok, !page.title.isEmpty, page.title == f.reply["title"] as? String,
          page.blocks.count == raw(f.reply, "blocks").count, !page.blocks.isEmpty,
          page.asAdmin == (f.reply["as_admin"] as? Bool ?? false), page.adminParts == (f.reply["admin_parts"] as? Bool ?? false),
          page.section == f.reply["section"] as? String,
          page.forms.count == sent.count,
          page.forms.allSatisfy({ $0.drawnAsAdmin == page.asAdmin }),
          zip(page.forms, sent).allSatisfy({ form, s in
              let actions = s["actions"] as? [[String: Any]] ?? []
              let fields = s["fields"] as? [[String: Any]] ?? []
              return form.id == s["id"] as? String && form.section == s["section"] as? String
                  && form.actions.map(\.label) == actions.map { $0["label"] as? String ?? "" }
                  && form.actions.map(\.proof) == actions.map { $0["proof"] as? Bool ?? false }
                  && form.fields.map(\.name) == fields.map { $0["name"] as? String ?? "" }
          }) else { return nil }
    return page
}
func sent(_ form: AdminForm) -> [String: Any] {
    PageRules.saveBody(AdminRules.saveBody(form, action: form.actions.first, entered: [:]), asAdmin: form.drawnAsAdmin)
}
let adminPage = readAgrees("read_admin_page")
let partsPage = readAgrees("read_staff_page_admin_parts")
let asAdminPage = readAgrees("read_staff_page_as_admin")
let endedPage = readAgrees("read_page_that_ended")
check(adminPage != nil && partsPage != nil && asAdminPage != nil && endedPage != nil,
      "the server's own page answers: the title, every block, as_admin and admin_parts are read as the file has them, and each form keeps its buttons, their need for proof and its fields")
check(adminPage?.asAdmin == true && adminPage?.adminParts == false && (adminPage?.forms.count ?? 0) > 1
      && adminPage?.forms.allSatisfy({ !$0.actions.isEmpty && $0.actions.allSatisfy(\.proof) }) == true
      && partsPage?.asAdmin == false && partsPage?.adminParts == true && partsPage?.forms.count == 1
      && partsPage?.forms.first?.actions.contains(where: \.proof) == false
      && asAdminPage?.asAdmin == true && asAdminPage?.adminParts == false && asAdminPage?.forms.count == 1
      && asAdminPage?.forms.first?.actions.allSatisfy(\.proof) == true && asAdminPage?.proof?.proved == true && asAdminPage?.proof?.secondsLeft == 600
      && endedPage?.forms.isEmpty == true && endedPage?.blocks.count == 1 && endedPage?.asAdmin == false && endedPage?.adminParts == false,
      "a page drawn with an administrator's powers marks its saving buttons as needing proof; the same page without them does not, and says it has more to show; a page that ended is its one text")
let asAdminSend = asAdminPage.flatMap { $0.forms.first.map(sent) } ?? [:]
let plainSend = partsPage.flatMap { $0.forms.first.map(sent) } ?? [:]
check(asAdminSend["as_admin"] as? Bool == true && asAdminSend["page"] as? String == "credentials" && asAdminSend["section"] == nil
      && (asAdminSend["post"] as? [String: Any])?["user_id"] as? String == "4320"
      && plainSend["as_admin"] == nil && plainSend["page"] as? String == "credentials"
      && adminPage?.forms.allSatisfy({ sent($0)["as_admin"] as? Bool == true }) == true,
      "a form drawn as an administrator is sent with as_admin true and its hidden values; the same form drawn without is sent without it")

// The saves.
let refused = fixture("save_field_errors")
var refusedErrors: [String: String] = [:]
var refusedSummary = ""
if case .refused(let summary, let errors, let proof) = AdminRules.outcome(refused.answer, section: "credentials", query: [:]), proof?.proved == true {
    refusedErrors = errors
    refusedSummary = summary
}
let refusedNext = parseAdminNext(refused.reply["next"])
let tied = asAdminPage?.forms.first.map { AdminRules.fieldErrors($0, refusedErrors) } ?? [:]
check(refused.status == 422 && !refused.answer.ok && refusedSummary == "Name the credential, since Other is chosen."
      && refusedErrors == ["other_name": "Name the credential, since Other is chosen."] && tied == refusedErrors
      && refusedNext == AdminNext(section: "credentials", query: ["user": "4320"], anchor: "add-h", toAdmin: false),
      "a refused save gives the server's sentence, its error under the field's name (a field of the form that was drawn), and where the page stands")
let unproved = fixture("save_proof_required")
var unprovedSaid: String?
var unprovedProof: AdminProof?
if case .needsProof(let message, let proof) = AdminRules.outcome(unproved.answer, section: "credentials", query: [:]) { unprovedSaid = message; unprovedProof = proof }
check(unproved.status == 403 && unproved.answer.proofRequired
      && unprovedSaid == "Confirm it is you first: this change needs your password and a code again. Nothing was changed."
      && unprovedProof?.proved == false && unprovedProof?.codeKind == "email" && unprovedProof?.lastsMinutes == 10,
      "a save that needs proof of identity is known as that (not as a refusal or as no access), with the server's sentence and how this account proves it")
let done = fixture("save_done")
var doneSaid: String?
var doneNext: AdminNext?
var doneDrew = true
if case .saved(let message, let next, let page, let proof) = AdminRules.outcome(done.answer, section: "credentials", query: [:]), proof?.proved == true {
    doneSaid = message; doneNext = next; doneDrew = page != nil
}
check(done.status == 200 && doneSaid == "Saved V449P Synthetic Certificate." && !doneDrew
      && doneNext == AdminNext(section: "credentials", query: ["user": "4320"], anchor: nil, toAdmin: false),
      "a finished save gives the server's message and the page to read next")

// A list in a page's query (a GET form's group of ticked boxes) is one text: each item followed by U+001F
// (always a trailing separator, so one item alone is still a list to the server).
let listPage = parseAdminPage(["ok": true, "section": "custom_reports", "title": "Custom reports", "query": ["subject": "clients", "cols": "name\u{1F}status\u{1F}"],
    "blocks": [[
        "type": "form", "id": "f1", "section": "custom_reports", "method": "get", "query": ["subject": "clients", "cols": "name\u{1F}status\u{1F}"], "hidden": [:] as [String: Any],
        "fields": [
            ["type": "choice", "id": "cols", "name": "cols", "label": "Columns", "multiple": true, "value": ["name", "status"],
             "options": [["value": "name", "label": "Name"], ["value": "status", "label": "Status"], ["value": "city", "label": "City"]]],
            ["type": "choice", "id": "sort", "name": "sort", "label": "Sort by", "multiple": false, "value": "name",
             "options": [["value": "name", "label": "Name"], ["value": "city", "label": "City"]]],
            ["type": "toggle", "id": "desc", "name": "desc", "label": "Largest first", "value": false, "on_value": "1"],
        ] as [[String: Any]],
        "actions": [["label": "Run report", "name": "run", "value": "1"]],
    ] as [String: Any]]])
let listForm = listPage.forms.first
let listField = listForm?.fields.first { $0.name == "cols" }
let listRun = listForm?.actions.first
func listQuery(_ entered: [String: AdminEntry]) -> [String: String] {
    guard let listForm else { return ["": "no form"] }
    return AdminRules.filterQuery(listForm, action: listRun, entered: entered)
}
let listKey = listField?.key ?? ""
let listSent = PageRules.readBody(page: "custom_reports", query: listQuery([listKey: .list(["status", "city"])]), part: nil)
let listWire = (try? JSONSerialization.data(withJSONObject: listSent)).flatMap { String(data: $0, encoding: .utf8) } ?? ""
let listBack = ((try? JSONSerialization.jsonObject(with: Data(listWire.utf8))) as? [String: Any])?["query"] as? [String: String]
check(AdminRules.listSeparator.unicodeScalars.map(\.value) == [0x1F]
      && listForm?.isFilter == true && listField?.multiple == true && listField?.values == ["name", "status"] && listRun?.label == "Run report"
      && listQuery([:]) == ["subject": "clients", "cols": "name\u{1F}status\u{1F}", "sort": "name", "run": "1"]
      && listQuery([listKey: .list(["status", "city"])])["cols"] == "status\u{1F}city\u{1F}"
      && listQuery([listKey: .list(["city"])])["cols"] == "city\u{1F}"
      && listQuery([listKey: .list([])]) == ["subject": "clients", "sort": "name", "run": "1"]
      && listQuery([listKey: .list(["", "name"])])["cols"] == "name\u{1F}"
      && listWire.lowercased().contains("status\\u001fcity\\u001f") && listBack?["cols"] == "status\u{1F}city\u{1F}"
      && (listForm.map { AdminRules.post($0, action: listRun, entered: [listKey: .list(["status", "city"])])["cols"] as? [String] } ?? nil) == ["status", "city"],
      "a filter's group of ticked boxes goes in the page's query as one text, each item followed by U+001F: as read, as changed, one item alone (still with its separator), left out when nothing is ticked, and whole through the request's JSON")
"""
_pgfxdir = root / 'tests/fixtures/pages449'
static_check(sorted(f.name for f in _pgfxdir.glob('*.json')) == ['pages.json', 'read_admin_page.json', 'read_page_that_ended.json', 'read_staff_page_admin_parts.json',
                                                               'read_staff_page_as_admin.json', 'save_done.json', 'save_field_errors.json', 'save_proof_required.json'],
             '4.49.0 pages: the server\'s real answers for the page family are in tests/fixtures/pages449, and each one is checked below')
with tempfile.TemporaryDirectory(prefix='cms-449pagesfx-') as _pgfxtmp:
    (Path(_pgfxtmp) / 'main.swift').write_text('import Foundation\n' + _pgfx)
    (Path(_pgfxtmp) / 'AdminModel.swift').write_text(_pgmodel)
    subprocess.run(['swiftc', '-module-cache-path', str(Path(_pgfxtmp) / 'm'), str(Path(_pgfxtmp) / 'main.swift'), str(Path(_pgfxtmp) / 'AdminModel.swift'),
                    '-o', str(Path(_pgfxtmp) / 't')], check=True)
    _pgfxran = subprocess.run([str(Path(_pgfxtmp) / 't'), str(_pgfxdir)], capture_output=True, text=True)
    print(_pgfxran.stdout, end='')
    static_check(_pgfxran.returncode == 0 and _pgfxran.stdout.count('PASS: ') == 8,
                 '4.49.0 pages: the list, each page as read (plain, with more to show, as an administrator, an administration page, a page that ended) and each save (done, a field error, proof needed) are parsed from the server\'s real answers as the apps parse them, and a list in a query is one text, each item followed by U+001F')
# 4.49.0 pages: a file that holds more for an administrator (a client's file). Without a fresh proof the server answers
# page_read with a page (one text, admin_parts) in place of the file: every way a page is asked for pushes the page
# screen when a page arrives; after "Confirm it is you" the page is read again and the file arrives, said once, and the
# screen is then the one of a page that was only a file (never "the administrator parts were not shown").
_pgpages = (root / 'ios/Sources/WebsitePages.swift').read_text()
_pgviews = (root / 'ios/Sources/AdminViews.swift').read_text()
_pgopen = swift_func(_pgpages, 'func open(page: String, query: [String: String], part: String?, key: String, title: String, api: API) {')
_pgfollow = swift_func(_pgviews, 'func follow(page id: String, query: [String: String], anchor: String?, label: String, line: String, api: API) {')
_pgtook = swift_func(_pgviews, 'private func took(_ file: AdminFileAnswer) {')
_pgparts = swift_func(_pgviews, 'private func readWithParts(_ api: API) async {')
_pgload = _pgviews[_pgviews.index('    func load(_ api: API, keepNotice: Bool = false'):_pgviews.index('    private func took(_ file: AdminFileAnswer) {')]
static_check(_pgopen.index('if let file = answer.file {') < _pgopen.index('if answer.ok {') < _pgopen.index('push(.page(id: page, query: query, anchor: nil, part: part, handOff: PageHandOff.keep(answer)))')
             and _pgfollow.index('if let file = answer.file {') < _pgfollow.index('} else if answer.ok {') < _pgfollow.index('pages?.push(.page(id: id, query: query, anchor: anchor, part: nil, handOff: PageHandOff.keep(answer)))')
             and 'page: "client_export", query: ["id": String(clientId)]' in (root / 'ios/Sources/ClientsView.swift').read_text()
             and 'var offersAdminParts: Bool { family == .page && page?.adminParts == true }' in _pgviews
             and 'Button { model.askProofForParts() } label: {' in _pgviews and 'Text(PageRules.confirmParts)' in _pgviews
             and 'static let confirmParts = "Confirm it is you to see the administrator parts of this page"' in _pgmodel
             and 'if partsProof {' in _pgviews and 'Task { await readWithParts(api) }' in _pgviews
             and _pgparts.index('partsRead = true') < _pgparts.index('await load(api)') < _pgparts.index('partsRead = false')
                 < _pgparts.index('guard !fileAnswered, page != nil else { return }') < _pgparts.index('fail(nil, PageRules.partsNotShown)')
             and _pgload.index('fileAnswered = false') < _pgload.index('if answer.file != nil || answer.fileLost {') < _pgload.index('fileAnswered = true')
                 < _pgload.index('if let file = answer.file { took(file) } else { fail(nil, answer.message) }')
             and _pgtook.index('if partsRead, let shownPage = page {') < _pgtook.index('titleKept = shownPage.title') < _pgtook.index('page = nil')
                 < _pgtook.index('if page == nil { fileOnly = file.name }') < _pgtook.index('notice = PageRules.downloaded(file.name)') < _pgtook.index('pages.offer(file)')
             and _pgtook.count('A11y.announce') == 0 and _pgpages.count('A11y.announce(said, queued: true)') == 1
             and 'var title: String { page?.title ?? titleKept }' in _pgviews
             and '} else if let name = model.fileOnly {' in _pgviews and 'Text(PageRules.fileOnlyAgain)' in _pgviews,
             '4.49.0 pages: a download that answers with a page (a client\'s file for an administrator without a fresh proof) pushes the page screen from every entry point; after "Confirm it is you" the file that arrives is offered and said once, the words that asked for the proof go, and "Download it again" is offered')
_pgrecrun = 'import Foundation\nenum RecordingRules {\n' + '\n'.join([
    '    static let noMicrophoneSound = "No sound has come from the microphone for a minute. Check that it is not muted and that it is the right one."',
    '    static let microphoneBack = "The microphone stopped for a few seconds because the sound device changed. It is recording again."',
    _pgrec[_pgrec.index('    static let ownPhrases = ['):_pgrec.index('    // MARK: After 4.47.1 (the recording audit)')],
    swift_func(_pgrec, 'static func bluetoothWarning(_ name: String) -> String {'),
    swift_func(_pgrec, 'static func macOwnMicrophoneRefused(_ name: String) -> String {'),
    swift_func(_pgrec, 'static func microphoneChangedMessage(_ name: String, bluetooth: Bool) -> String {'),
    swift_func(_pgrec, 'static func removingOwnPhrases(_ text: String) -> String {'),
]) + '\n}\n' + r"""
func check(_ ok: Bool, _ label: String) { if !ok { print("FAIL: " + label); exit(1) }; print("PASS: " + label) }
let said = "We opened the mail app. " + RecordingRules.microphoneChangedMessage("Desk Microphone", bluetooth: false) + " Then the client read two messages. "
    + RecordingRules.microphoneChangedMessage("Travel Buds", bluetooth: true) + " " + RecordingRules.microphoneBack + " "
    + RecordingRules.macOwnMicrophoneRefused("Travel Buds") + " The client is now recording from memory what was practised."
check(RecordingRules.removingOwnPhrases(said) == "We opened the mail app. Then the client read two messages. The client is now recording from memory what was practised."
      && RecordingRules.removingOwnPhrases("now recording from desk microphone. Good.") == "Good."
      && RecordingRules.removingOwnPhrases("Now recording from a name with no end") == "Now recording from a name with no end"
      && RecordingRules.removingOwnPhrases("Recording started. We practised VoiceOver.") == "We practised VoiceOver.",
      "the app's microphone sentences are taken out of a transcript with the device's name; speech that only resembles them stays")
"""
with tempfile.TemporaryDirectory(prefix='cms-449rec-') as _pgtmp2:
    (Path(_pgtmp2) / 'main.swift').write_text(_pgrecrun)
    subprocess.run(['swiftc', '-module-cache-path', str(Path(_pgtmp2) / 'm'), str(Path(_pgtmp2) / 'main.swift'), '-o', str(Path(_pgtmp2) / 't')], check=True)
    _pgran2 = subprocess.run([str(Path(_pgtmp2) / 't')], capture_output=True, text=True)
    print(_pgran2.stdout, end='')
    static_check(_pgran2.returncode == 0 and _pgran2.stdout.count('PASS: ') == 1,
                 '4.49.0: the microphone sentences are taken out of a transcript, compiled and run')
# 4.49.0 (casework), iPhone and Mac: the daily casework on the server's new actions (inc/api_449.php), as the
# apps' own screens. The words, replies and rules are in CaseworkRules.swift (Foundation only: compiled and run
# below); the screens are in CaseworkViews.swift; the rest are hooks in the screens that already existed.
_cw = {p.name: p.read_text() for p in sorted((root / 'ios/Sources').glob('*.swift'))}
_cwrules, _cwviews = _cw['CaseworkRules.swift'], _cw['CaseworkViews.swift']
_cwserver = (root / 'public/inc/api_449.php').read_text()
_cwall = '\n'.join(_cw.values())
_cwacts = ['closed_sessions', 'close_sessions_choices', 'close_sessions', 'homework_practice', 'homework_feedback', 'ai_homework_draft', 'doc_review_ack', 'add_referral',
           'invoice_preview', 'generate_invoice', 'portal_request_publish', 'portal_requests_close', 'note_versions', 'ai_quality', 'ai_quality_rate', 'work_log_signature']
static_check(all('api.call("%s"' % a in _cwall and "case '%s': {" % a in _cwserver for a in _cwacts)
             # None is kept to send later, none is read from or written to the offline copy, and nothing of them is written to the device.
             and not any(re.search(r'(enqueue|callCached)\("%s"' % a, _cwall) for a in _cwacts)
             and not any(w in _cwviews for w in ('enqueue(', 'callCached(', 'DraftStore', 'OfflineCache', 'FileManager', 'UserDefaults', 'URLCache', 'Keychain', 'NSLog', 'print(', '.write(to:',
                                                 '.accessibilityHint(', '.navigationDestination('))
             and 'import SwiftUI' not in _cwrules and 'import UIKit' not in _cwrules and 'import AppKit' not in _cwrules
             # The two that create something are sent with one key for the life of the form, and say so when no answer came.
             and _cwviews.count('body["idem_key"] = idem.key(for: body)') == 2 and _cwviews.count('idem.answered()') == 2 and _cwviews.count('idem.failed(error)') == 2
             and 'showFormError(IdemKey.message(for: error, what: "the referral"), in: &self.error, field: field)' in _cwviews
             and 'failed(IdemKey.message(for: error, what: "the invoice"))' in _cwviews,
             '4.49.0 (casework): each new action is called by the name the server has, none is queued or kept offline, nothing of them is written to the device, and a referral and an invoice are sent once with a key')
# tests/ios_models.py lifts every `struct X: Decodable` out of its file without the helpers beside it, so the
# casework replies declare Decodable in extensions and are compiled whole here instead.
def _cwblock(text, start, opened):
    """A declaration from `start` to the brace that closes the one ending at `opened`."""
    depth, end = 1, opened
    while depth:
        depth += {'{': 1, '}': -1}.get(text[end], 0)
        end += 1
    return text[start:end]
static_check(not re.search(r'\bstruct\s+\w+\s*:\s*[^\n{]*\bDecodable\b[^\n{]*\{', _cwrules)
             and len(re.findall(r'^extension [\w.]+: Decodable \{\}$', _cwrules, re.M)) == 20
             and not [n for n, t in _cw.items() if n not in ('CaseworkRules.swift', 'CaseworkViews.swift')
                      for m in re.finditer(r'\bstruct\s+\w+\s*:\s*[^\n{]*\bDecodable\b[^\n{]*\{', t)
                      if re.search(r'\bCasework(Words|Notes|Fields)\b', _cwblock(t, m.start(), m.end()))],
             '4.49.0 (casework): the casework replies are Decodable by extension, and no reply model elsewhere leans on the casework helpers (the website suite compiles each model on its own)')
# The app's own words that are also the server's are the server's, word for word.
_cwwords = dict(re.findall(r'static let (\w+) = "((?:[^"\\]|\\.)*)"', _cwrules))
_cwphp = _cwserver + (root / 'public/inc/workflows.php').read_text() + (root / 'public/inc/portal_history.php').read_text()
_cwbad = [k for k in ('bulkTitle', 'bulkButton', 'bulkConfirm', 'bulkNone', 'practiceNote', 'practiceEmpty', 'feedbackLabel', 'feedbackSaved', 'feedbackEmpty', 'noClosed',
                      'ackEmpty', 'ackStale', 'referralNoName', 'closeNone', 'ratingLabel', 'commentLabel', 'ratingMissing', 'saveFeedback')
          if "'" + _cwwords.get(k, '\0').replace("'", "\\'") + "'" not in _cwphp and "'" + _cwwords.get(k, '\0').replace("'", "\\'") + " " not in _cwphp]
static_check(_cwbad == [] and "'statuses' => ['Completed', 'No Show', 'Cancelled']" in _cwserver and '["Completed", "No Show", "Cancelled"]' in _cwrules
             and "'ratings' => ['Helpful', 'Incorrect', 'Missing information', 'Accessibility issue']" in _cwserver
             and '["Helpful", "Incorrect", "Missing information", "Accessibility issue"]' in _cwrules
             and "'feedback_max' => 2000" in _cwserver and 'f.int("feedbackMax") ?? 2000' in _cwrules and "'comment_max' => 1000" in _cwserver and 'f.int("commentMax") ?? 1000' in _cwrules
             and 'static let ackMax = 1000' in _cwrules and 'static let referralNameMax = 120' in _cwrules and 'static let referralReasonMax = 255' in _cwrules
             and 'static let noteSubjectMax = 255' in _cwrules and "api_text($input, 'session_subject', 255, 'The session note subject')" in (root / 'public/api.php').read_text()
             and 'static let closeChoices = ["Done", "Declined"]' in _cwrules,
             '4.49.0 (casework): where the app has words of its own for a value the server may leave out, they are the server\'s words, and each box takes what the server takes (%s)' % _cwbad)
# Show more: one pattern, in every list that was cut.
_cwmore = (('TrackDetailView.swift', 'ShowMoreRow(noun: CaseworkWords.notesNoun, paging: notesPaging) { Task { await loadMoreNotes() } }',
            'api.call("track_notes", query: ["track_id": String(track.id), "notes_offset": String(notesPaging.next)])', 'showedMore(fresh.count) { focusedNote = fresh.first?.id }'),
           ('TrackDetailView.swift', 'ShowMoreRow(noun: "hours", paging: hoursPaging) { Task { await loadMoreHours() } }',
            'api.call("work_logs", query: ["track_id": String(track.id), "offset": String(hoursPaging.next)])', 'showedMore(fresh.count) { focusedLog = fresh.first?.id }'),
           ('TrackDetailView.swift', 'ShowMoreRow(noun: "history", paging: paging) { Task { await loadMore() } }',
            'api.call("goal_progress", query: ["goal": String(goalId), "offset": String(paging.next)])', 'showedMore(r.history.count) { focusedEntry = first }'),
           ('EquipmentView.swift', 'ShowMoreRow(noun: "service history", paging: servicePaging) { Task { await loadMoreService() } }',
            'api.call("equipment_detail", query: ["id": String(itemId), "offset": String(servicePaging.next)])', 'showedMore(r.maintenance.count) { focusedService = first }'),
           ('ProgramsView.swift', 'ShowMoreRow(noun: "sessions", paging: sessionsPaging) { Task { await loadMoreSessions() } }',
            'api.call("cohort", query: ["id": String(id), "offset": String(sessionsPaging.next)])', 'showedMore(fresh.count) { focusedSession = fresh.first?.id }'),
           ('ReferralsView.swift', 'ShowMoreRow(noun: "referrals", paging: paging) { Task { await loadMore() } }',
            'query["offset"] = String(paging.next)\n            let r: ReferralsResponse = try await api.call("referrals", query: query)', 'showedMore(fresh.count) { focusedReferral = fresh.first?.id }'),
           ('IncidentsView.swift', 'ShowMoreRow(noun: "incidents", paging: paging) { Task { await loadMore() } }',
            'query["offset"] = String(paging.next)\n            let r: IncidentsResponse = try await api.call("incidents", query: query)', 'showedMore(fresh.count) { focusedIncident = fresh.first?.id }'),
           ('ProcurementView.swift', 'ShowMoreRow(noun: "device requests", paging: paging) { Task { await loadMore() } }',
            'api.call("device_requests", query: ["offset": String(paging.next)])', 'showedMore(fresh.count) { focusedRequest = fresh.first?.id }'),
           ('CaseworkViews.swift', 'ShowMoreRow(noun: CaseworkWords.closedNoun, paging: paging) { Task { await loadMore() } }',
            'api.call("closed_sessions", query: applied.query(offset: paging.next))', 'showedMore(fresh.count) { focused = fresh.first?.id }'),
           ('CaseworkViews.swift', 'ShowMoreRow(noun: CaseworkWords.practiceNoun, paging: paging) { Task { await loadMore() } }',
            'q["offset"] = String(paging.next)\n            let r: PracticeReply = try await api.call("homework_practice", query: q)', 'showedMore(fresh.count) { focused = fresh.first?.id }'))
_cwmorebad = ['%s: %s' % (f, w) for f, button, fetch, focus in _cwmore for w, ok in (('the button', button in _cw[f]), ('the next page', fetch in _cw[f]), ('focus and the count', focus in _cw[f])) if not ok]
_cwshowed = swift_func(_cwviews, '@MainActor func showedMore(_ count: Int, focus: @escaping @MainActor () -> Void) {')
_cwrow = swift_decl(_cwviews, 'struct ShowMoreRow: View')
static_check(_cwmorebad == [] and sum(t.count('ShowMoreRow(noun:') for t in _cw.values()) == len(_cwmore)
             and sum(t.count('guard paging.begin() else { return }') + len(re.findall(r'guard \w+Paging\.begin\(\) else \{ return \}', t)) for t in _cw.values()) == len(_cwmore)
             and sum(len(re.findall(r'guard \w*[pP]aging\.token == token else \{ return \}', t)) for t in _cw.values()) == 2 * len(_cwmore)
             and _cwshowed.index('focus()') < _cwshowed.index('A11y.announce(words, queued: true)') and 'guard count > 0 else { announce(words); return }' in _cwshowed
             and 'let name = paging.busy ? CaseworkWords.wait : CaseworkWords.showMore(noun)' in _cwrow and '.disabled(paging.busy)' in _cwrow
             and '.accessibilityValue(paging.busy ? CaseworkWords.working : "")' in _cwrow and 'if let problem = paging.error { ErrorBanner(message: problem, announces: false) }' in _cwrow
             # The older sentences stay for a server that does not page (it sends no `more`), and are not shown beside the button.
             and 'if notesLoaded && notesCapped && !notesPaging.more {' in _cw['TrackDetailView.swift']
             and 'if workLogsLoaded, !hoursPaging.more, let total = workLogsTotal, total > workLogs.count {' in _cw['TrackDetailView.swift']
             and 'if loaded, !paging.more, let cut = ClientParity.historyCutLine(shown: history.count, total: total) {' in _cw['TrackDetailView.swift']
             and 'if !paged, (d.maintenanceTotal ?? 0) > d.maintenance.count {' in _cw['EquipmentView.swift']
             and 'if !paged, let total = d.sessionsTotal, total > d.sessions.count {' in _cw['ProgramsView.swift']
             and 'if loaded, !paging.more, let total, let cut = referralsCutText(shown: referrals.count, total: total) {' in _cw['ReferralsView.swift']
             and 'notesPaging = ShowMore(more: api.serverAtLeast(4, 49) && (r.notesTotal ?? 0) > r.notes.count,' in _cw['TrackDetailView.swift'],
             '4.49.0 (casework): "Show more" is one pattern in all ten lists: it asks for the page after the rows listed, drops a page asked for before a reload, puts VoiceOver on the first new row and then says how many were added, and reads "Please wait…" while it works (%s)' % _cwmorebad)
# 1 and 16: the Schedule's closed sessions and several ended sessions at once.
_cwsched = swift_decl(_cw['ScheduleView.swift'], 'struct ScheduleView: View')
_cwclosed = swift_decl(_cwviews, 'struct ClosedSessionsView: View')
_cwbulk = swift_decl(_cwviews, 'struct CloseSessionsSheet: View')
static_check(_cwsched.index('Toggle("My sessions only", isOn: $mineOnly)') < _cwsched.index('OpenButton(value: ScheduleRoute.closed) {') < _cwsched.index('if let bulkTitle {')
             and 'case .closed: ClosedSessionsView()' in _cwsched and 'Label(CaseworkWords.closedTitle, systemImage: "clock.arrow.circlepath")' in _cwsched
             and 'bulkTitle = choices.offered ? choices.title : nil' in _cwsched and 'guard live, api.serverAtLeast(4, 49) else { bulkTitle = nil; return }' in _cwsched
             and 'await probeBulkClose(live: savedAt == nil)' in _cwsched
             and '.sheet(isPresented: $showingBulkClose, onDismiss: announceSheetResult) {\n                CloseSessionsSheet { message in\n                    confirmation = message\n                    sheetResult = message' in _cwsched
             and all(s in _cwclosed for s in ('HelpedPicker("Client", errorName: "Client", selection: $draft.clientId) {', 'if let offices = reply?.offices, !offices.isEmpty {',
                                              'HelpedPicker("Status", errorName: "Status", selection: $draft.status) {', 'TypedDateField("From", day: $draft.from, entries: typed, allowsEmpty: true)',
                                              'TypedDateField("To", day: $draft.to, entries: typed, allowsEmpty: true)', 'Toggle(CaseworkWords.taughtByMe, isOn: $draft.mine)',
                                              'if typed.refuses(&error) { return }', 'Text(reply.emptyText).foregroundStyle(Color.secondaryText)',
                                              'if announcing { announce(r.sessions.isEmpty ? r.emptyText : CaseworkWords.closedCount(r.total ?? r.sessions.count)) }',
                                              '.rowSummary(s.spoken(when: when, checkedIn: checkedIn))', 'if s.canWriteNote && api.can("clients") {',
                                              'if let track = s.trackId, s.workLogId != nil {', 'CaseworkLink(route: .client(s.clientId)) {',
                                              'SessionNoteSheet(request: request) { message in noteSaved = message }',
                                              'refusal: { field = caseworkField($0, ClosedFilters.fieldName) })', 'showFormError(error.localizedDescription, in: &self.error, field: field)'))
             and all(s in _cwbulk for s in ('ErrorFocusForm(inNavigationStack: true, error: error, title: title) {', 'Text(c.sessionsLabel).macSectionHeading().accessibilityAddTraits(.isHeader)',
                                            'HelpedPicker(c.toLabel, errorName: c.toLabel, selection: $to) {', 'CaseworkFormButton(title: c.button, busy: busy) { submit(c) }',
                                            '.confirmationDialog(c.confirm, isPresented: $confirming, titleVisibility: .visible) {\n                            Button(c.button) { Task { await send() } }',
                                            'showFormError(CaseworkWords.bulkNone, in: &error, field: c.sessionsLabel)', 'if first { toggle.errorField(group, spokenLabel: s.label) } else { toggle }',
                                            'api.call("close_sessions", body: ["session_ids": chosen.sorted(), "to": to], refusal: { reply in',
                                            'skipped = CloseSessionsResult.skipped(inRefusal: reply)', 'onDone(CloseSessionsResult.said(r.message ?? "\\(r.recorded) recorded.", skipped: r.skipped))',
                                            'let said = CloseSessionsResult.said(error.localizedDescription, skipped: skipped)', 'if !skipped.isEmpty { await load() }',
                                            'showFormError(said, in: &self.error, field: field)', '.interactiveDismissDisabled(busy)'))
             and 'guard !completedOffline.contains(session.id) else { return false }' in swift_func(_cwsched, 'private func canCheckIn(_ session: Session, at now: Date) -> Bool {'),
             '4.49.0 (casework 1, 16): the Schedule opens Closed sessions with the website\'s filters and a typed From and To, offers "Record several…" only while the server offers it and never from the saved copy, asks the server\'s question, reads who was left out with the result or the refusal, and hides Check in for a completion kept on the device')
# 2, 3: practice updates and feedback; homework drafted from a note.
_cwhw = _cw['DocumentsAndHomework.swift']
_cwassign = swift_decl(_cwhw, 'struct AssignHomeworkSheet: View')
_cwnote = swift_decl(_cwviews, 'struct NoteCaseworkButtons: View')
_cwpractice = swift_decl(_cwviews, 'struct PracticeUpdatesView: View') + swift_decl(_cwviews, 'struct PracticeFeedbackSheet: View')
static_check('private var offersPractice: Bool { api.can("clients") && api.serverAtLeast(4, 49) }' in _cwhw
             and 'CaseworkLink(route: .practice(clientId: clientId, homeworkId: item.id, title: item.title)) {' in _cwhw
             and '.accessibilityLabel("\\(CaseworkWords.practiceTitle): \\(item.title)")' in _cwhw
             and 'CaseworkLink(route: .practice(clientId: clientId, homeworkId: nil, title: nil)) {\n                    Label(CaseworkWords.practiceRow, systemImage: "text.bubble")' in _cwhw
             and all(s in _cwpractice for s in ('homeworkId.map { ["homework_id": String($0)] } ?? ["client_id": String(clientId)]', 'Text(reply.note).font(.callout)',
                                                'if updates.isEmpty { Text(reply.emptyText).foregroundStyle(Color.secondaryText) }',
                                                '.rowSummary(u.spoken(reported: reported, feedbackWhen: u.feedbackAt.map(formatDateTime)))',
                                                'CaseworkRowButton(visible: u.feedbackButton, name: u.feedbackButtonName(reported: reported),',
                                                'CaptionedField(label: "\\(label) (required)", text: $text, prompt: label, lines: 3...10, errorName: label)', '.keeps($text, to: most)',
                                                'showFormError(CaseworkWords.feedbackEmpty, in: &error, field: label)',
                                                'api.call("homework_feedback", body: ["practice_id": update.id, "feedback": typed],',
                                                'onSaved(r.message ?? CaseworkWords.feedbackSaved, r.update)', 'question: "Discard the feedback you typed?"'))
             and 'track != nil && api.can("clients") && api.aiHas("homework_draft") && api.serverAtLeast(4, 49)' in _cwnote
             and 'api.call("ai_homework_draft", body: ["track_id": track.id, "note_id": note.id])' in _cwnote
             and 'AssignHomeworkSheet(tracks: [track], draft: d) { message in assigned(message) }' in _cwnote and 'failed(error.localizedDescription)' in _cwnote
             and 'name: "\\(CaseworkWords.draftHomework): \\(note.subject)"' in _cwnote
             and 'var draft: HomeworkDraft? = nil' in _cwassign and _cwassign.index('opened = values') < _cwassign.index('if item == nil, let draft {')
             and all(s in _cwassign for s in ('title = draft.title', 'instructions = draft.instructions', 'hasDue = draft.dueDate != nil',
                                              'if let date = draft.dueDate.flatMap(APIDate.parseDay) { dueDate = date }', 'A11y.announce(said, queued: true)',
                                              'Text(draft.message).font(.callout)', 'if let warning = draft.warning {',
                                              'Text(CaseworkWords.aiDraftHeading).macSectionHeading().accessibilityAddTraits(.isHeader)'))
             and 'noteCasework(note)' in _cw['TrackDetailView.swift'] and 'NoteCaseworkButtons(note: note, track: track,' in _cw['TrackDetailView.swift'],
             '4.49.0 (casework 2, 3): a client\'s homework opens its practice updates (all, or one assignment\'s) with the server\'s words and a feedback box of the server\'s size; "Draft homework from this note" fills the app\'s Assign homework form after it is opened, so nothing is saved until Assign and leaving asks first, and shows the server\'s sentence and warning')
# 4, 5: the documentation review's rationale; a referral added by staff.
_cwdoc = swift_decl(_cw['DocReviewView.swift'], 'struct DocReviewView: View')
_cwack = swift_decl(_cwviews, 'struct DocReviewAckSheet: View')
_cwref = swift_decl(_cw['ReferralsView.swift'], 'struct ReferralsView: View')
_cwadd = swift_decl(_cwviews, 'struct AddReferralSheet: View')
static_check('api.can("clients") && api.serverAtLeast(4, 49) && !item.fingerprint.isEmpty' in _cwdoc
             and 'CaseworkRowButton(visible: CaseworkWords.ackButton,\n                                              name: "\\(CaseworkWords.ackButton): \\(item.clientName), \\(item.subject)",' in _cwdoc
             and '.sheet(item: $acking, onDismiss: afterAck) { item in' in _cwdoc and 'A11y.announce(message, queued: true)' in _cwdoc
             and 'fingerprint = ' in between(_cw['DocReviewView.swift'], 'struct DocReviewItem', 'struct DocReviewView: View')
             and all(s in _cwack for s in ('CaptionedField(label: "\\(CaseworkWords.ackLabel) (required)", text: $rationale, prompt: CaseworkWords.ackLabel,', '.keeps($rationale, to: CaseworkWords.ackMax)',
                                           'showFormError(CaseworkWords.ackEmpty, in: &error, field: Self.box)',
                                           'body: ["note_id": item.noteId, "fingerprint": item.fingerprint, "rationale": typed],', 'stale = (reply["stale"] as? Bool) == true',
                                           'if let fresh = await reload() {\n                item = fresh\n                showFormError(message, in: &self.error)',
                                           'onGone(message)\n                dismiss()', 'question: "Discard the reason you typed?"'))
             and 'if api.can("referrals") && api.serverAtLeast(4, 49) {\n                    Button { showingAdd = true } label: { Label(CaseworkWords.addReferral, systemImage: "plus") }' in _cwref
             and 'AddReferralSheet { message in\n                    confirmation = message\n                    sheetResult = message\n                    Task { await load() }' in _cwref
             and all(s in _cwadd for s in ('CaptionedField(label: CaseworkWords.referralName, text: $name, prompt: "Name", errorName: "Name")', '.keeps($name, to: CaseworkWords.referralNameMax)',
                                           'CaptionedField(label: CaseworkWords.referralReason, text: $reason, prompt: "Reason", lines: 2...6, errorName: "Reason")',
                                           '.keeps($reason, to: CaseworkWords.referralReasonMax)', 'if let problem = ReferralEntry.problem(name: name) {',
                                           'var body = ReferralEntry.body(name: name, reason: reason)', 'refusal: { field = caseworkField($0, ReferralEntry.fieldName) })',
                                           'question: CaseworkWords.referralDiscard')),
             '4.49.0 (casework 4, 5): a flagged note offers "Record why this note is acceptable" with the note\'s fingerprint, and when the server says the note was edited the list is read again and the form keeps what was typed (or closes with the server\'s sentence when the note is no longer flagged); Referrals adds a referral with a name and an optional reason')
# 6, 7: a draft invoice from a track; client requests.
_cwinv = swift_decl(_cwviews, 'struct TrackInvoiceSection: View')
_cwreq = swift_decl(_cw['PortalRequestsView.swift'], 'struct PortalRequestsView: View')
_cwclose = swift_decl(_cwviews, 'struct CloseRequestsSheet: View')
static_check(all(s in _cwinv for s in ('if api.serverAtLeast(4, 49) && api.can("clients") {', 'HeadedSection(CaseworkWords.invoiceHeading) {', 'if !preview.summary.isEmpty { Text(preview.summary).font(.callout) }',
                                       'if preview.canGenerate {', 'Label(busy ? CaseworkWords.wait : preview.button, systemImage: "doc.badge.plus")',
                                       '.confirmationDialog(preview.confirm, isPresented: $confirming, titleVisibility: .visible) {',
                                       'api.call("invoice_preview", query: ["track_id": String(trackId)])', 'var body: [String: Any] = ["track_id": trackId]',
                                       'if made.id > 0 { screens?.open(.invoice(id: made.id, number: made.invoiceNumber)) }', '.sectionLoad(id: reloadToken) { await load() }'))
             and 'TrackInvoiceSection(trackId: track.id, reloadToken: invoiceToken,' in _cw['TrackDetailView.swift']
             and 'BuiltDocumentView(navigationTitle: number.isEmpty ? "Invoice" : "Invoice \\(number)", action: "invoice_document",' in _cwviews
             and 'canPublish = SessionNoteTarget.flag(c, .canPublish) ?? false' in _cw['PortalRequestsView.swift'] and 'canBulkClose = SessionNoteTarget.flag(c, .canBulkClose) ?? false' in _cw['PortalRequestsView.swift']
             and 'if r.canPublish && api.can("clients") {\n                CaseworkRowButton(visible: CaseworkWords.publishCopy,\n                                  name: RequestClosing.publishName(client: r.clientName, type: r.typeLabel),' in _cwreq
             and 'api.call("portal_request_publish", body: ["id": r.id])' in _cwreq
             and 'if api.can("clients"), RequestClosing.offered(d.requests.filter(\\.canBulkClose).count) {\n                            Button { closingSeveral = true } label: { Label(CaseworkWords.closeSeveral, systemImage: "checklist") }' in _cwreq
             and 'CloseRequestsSheet(requests: (data?.requests ?? []).filter(\\.canBulkClose),' in _cwreq
             and all(s in _cwclose for s in ('HelpedPicker(CaseworkWords.setThemTo, errorName: CaseworkWords.setThemTo, selection: $to) {', 'CaseworkFormButton(title: CaseworkWords.closeChosen, busy: busy) { Task { await send() } }',
                                             'showFormError(CaseworkWords.closeNone, in: &error, field: CaseworkWords.openRequests)',
                                             'api.call("portal_requests_close", body: ["request_ids": chosen.sorted(), "to": to], refusal: { reply in', 'if changedNothing { onStale() }',
                                             'if first { toggle.errorField(CaseworkWords.openRequests, spokenLabel: label) } else { toggle }')),
             '4.49.0 (casework 6, 7): the track screen says what an invoice would bill and offers the server\'s button with the server\'s question only when the server says it can be made, then opens the invoice; a records request offers "Publish a copy to the portal", and several open requests are set to Done or Declined at once when more than one can be')
# 8, 9, 11, 12, 14: more notes, a note's earlier versions, attendance by name, the note's subject, a signature.
_cwsig = swift_decl(_cwviews, 'struct WorkLogSignatureSheet: View')
_cwhours = _cw['LogHoursView.swift']
static_check('versions = (try? c.decodeIfPresent(Int.self, forKey: .versions)) ?? 0' in _cw['API.swift']
             and 'if note.versions > 0 {\n            CaseworkLink(route: .versions(noteId: note.id, subject: note.subject)) {\n                Text(CaseworkWords.earlierVersions(note.versions))' in _cwnote
             and '.accessibilityLabel("\\(CaseworkWords.earlierVersions(note.versions)): \\(note.subject)")' in _cwnote
             and 'NoteCaseworkButtons(note: note)' in _cw['ClientsView.swift'] and '.caseworkScreens()' in _cw['ClientsView.swift'] and '.caseworkScreens()' in _cw['TrackDetailView.swift']
             and 'reply = try await api.call("note_versions", query: ["note_id": String(noteId)])' in _cwviews and '.navigationTitle(reply?.heading ?? "Earlier versions")' in _cwviews
             and '.navigationDestination(for: CaseworkRoute.self) { route in\n                CaseworkRouteScreen(route: route).environment(\\.stackRouter, router)' in _cw['MacNavigation.swift']
             and 'if let who = s.attendance { Text(who).font(.caption).foregroundStyle(Color.secondaryText) }' in _cw['ProgramsView.swift']
             and 'return CaseworkWords.attendance(present: presentNames, absent: absentNames ?? [])' in _cw['ProgramsView.swift']
             and _cwhours.index('CaptionedField(label: CaseworkWords.noteSubject, text: $sessionSubject, errorName: "Session note subject")') < _cwhours.index('CaptionedField(label: "Session note (optional)", text: $sessionNote,')
             and '.keeps($sessionSubject, to: CaseworkWords.noteSubjectMax)' in _cwhours and 'if withNote && !subject.isEmpty { body["session_subject"] = subject }' in _cwhours
             and '"session_subject": sessionSubject]' in _cwhours and 'sessionSubject = subject' in _cwhours and _cwhours.count('sessionSubject = ""\n') == 3
             and '("session_subject", "Session note subject"),' in _cw['Parity445Clients.swift'] and '("The session note subject", "Session note subject"),' in _cw['Parity445Clients.swift']
             and 'if log.hasSignature && api.serverAtLeast(4, 49) {\n                        WorkLogSignatureButton(logId: log.id, entry: log.summary)' in _cw['TrackDetailView.swift']
             and 'hasSignature = (try? c.decodeIfPresent(Bool.self, forKey: .hasSignature)) ?? false' in _cw['TrackDetailView.swift']
             and all(s in _cwsig for s in ('signature = try await api.call("work_log_signature", query: ["id": String(logId)])', 'if !signature.text.isEmpty { Text(signature.text) }',
                                           '.accessibilityLabel(signature.alt)', 'if locked {\n                    signature = nil\n                    dismiss()', 'Text(CaseworkWords.signatureUnreadable)'))
             and _cwsig.index('Text(signature.text)') < _cwsig.index('.accessibilityLabel(signature.alt)')
             and 'name: "\\(CaseworkWords.viewSignature): \\(entry)"' in _cwviews,
             '4.49.0 (casework 8, 9, 11, 12, 14): a note that was edited offers "Earlier versions (N)" on the track screen and the client record; a Pre-ETS session says who was present and absent; Log hours has the note\'s subject above the note, kept in the draft and sent only with a note; a signed work entry offers "View signature", read each time with a plain call, with the server\'s words above the picture and its name on it, gone under the lock')
# 13 and the follow-ups: AI quality, an AI draft's warning, the hours note with suggested hours.
_cwai = _cw['AIToolsView.swift']
_cwquality = swift_decl(_cwviews, 'struct AIQualityView: View') + swift_decl(_cwviews, 'struct AIRatingSheet: View')
static_check('private var showQuality: Bool { api.serverAtLeast(4, 49) }' in _cwai and 'case .quality: AIQualityView()' in _cwai
             and 'OpenRow(value: AIToolRoute.quality) {\n                            Label(CaseworkWords.qualityTitle, systemImage: "star.bubble")\n                                .accessibilityLabel("\\(CaseworkWords.qualityTitle), \\(CaseworkWords.qualityHint)")' in _cwai
             and all(s in _cwquality for s in ('if reply.isAdmin {\n                    HeadedSection(CaseworkWords.qualityLast30) {', 'HeadedSection(CaseworkWords.qualityStaff) {',
                                               'HeadedSection(CaseworkWords.qualityHeading(requests.count)) {', '.rowSummary(r.spoken)',
                                               'CaseworkRowButton(visible: r.rateButton, name: r.rateButtonName, systemImage: "hand.thumbsup") { rating = r }',
                                               'HelpedPicker("\\(ratingLabel) (required)", errorName: ratingLabel, selection: $rating) {', 'ForEach(form?.ratings ?? [], id: \\.self) { Text($0).tag($0) }',
                                               '.keeps($comment, to: form?.commentMax ?? 1000)', 'showFormError(CaseworkWords.ratingMissing, in: &error, field: ratingLabel)',
                                               'api.call("ai_quality_rate", body: ["usage_id": request.id, "rating": rating, "comment": typed],'))
             and _cwai.count('CaseworkNotes.notice(') == 6 and _cwai.count('warning: r.warning)') == 5 and 'warning = r.warning' in _cwai
             and 'notice: CaseworkNotes.notice(incomplete ? aiDraftIncomplete : nil, warning: warning), reveal: $reveal)' in _cw['ClientEditSheet.swift']
             and 'var warning: String? = nil' in between(_cw['ClientsView.swift'], 'struct AIDraftResponse: Decodable {', '\n}\n')
             and ': "AI draft ready. Review it before using it.") + CaseworkNotes.added(result.warning))' in _cw['ATServicesView.swift'] and 'if let draftWarning {' in _cw['ATServicesView.swift']
             and '+ CaseworkNotes.added(r.warning))' in _cw['DashboardView.swift'] and 'if !items.isEmpty, let briefWarning {' in _cw['DashboardView.swift']
             and 'announce(said + CaseworkNotes.added(r.warning))' in _cw['Parity445Clients.swift'] and 'if items != nil, let briefWarning {' in _cw['Parity445Clients.swift']
             and 'if let hoursNote, !hoursNote.isEmpty, hours != nil {\n                        Text(hoursNote).font(.callout)' in _cw['SessionUpdates.swift']
             and 'else if let note = hoursNote?.trimmingCharacters' not in _cw['SessionUpdates.swift']
             and 'hoursNote = r.hoursNote\n                announce("\\(SessionUpdateRules.hoursText(hours.hours)) hour\\(hours.hours == 1 ? "" : "s") suggested for this track, under the note. Review before saving."\n                         + CaseworkNotes.added(r.hoursNote))' in _cw['ClientsView.swift'],
             '4.49.0 (casework 13 and follow-ups): AI quality is a row beside the AI tools, with what an administrator also sees and a rating form in the server\'s words; an AI draft\'s warning is shown with the draft and said once with its result; a note that comes with suggested hours is shown under them and said with them')
# The rules themselves, compiled alone and run on replies shaped as inc/api_449.php sends them.
_cwrun = r'''
func check(_ ok: Bool, _ label: String) { if !ok { print("FAIL: " + label); exit(1) }; print("PASS: " + label) }
/// A reply read as the app reads it: the server's snake_case names turned into camelCase.
func read<T: Decodable>(_ type: T.Type, _ json: String) -> T? {
    let decoder = JSONDecoder()
    decoder.keyDecodingStrategy = .convertFromSnakeCase
    return try? decoder.decode(type, from: Data(json.utf8))
}
struct Row: Identifiable { let id: Int }

// Show more.
var paging = ShowMore(more: true, count: 50, offset: 0)
let first = paging.token
let began = paging.begin()
let again = paging.begin()
paging.ended(more: true, count: 50, offset: 50)
var last = paging
_ = last.begin()
last.ended(more: true, count: 0, offset: 100)
var failing = ShowMore(more: true, count: 200)
_ = failing.begin()
failing.failed("Could not reach the server. Check your connection.")
var old = ShowMore(more: nil, count: 50)
check(began && !again && paging.more && paging.next == 100 && !paging.busy && paging.token == first
      && !last.more && last.next == 100
      && failing.more && !failing.busy && failing.next == 200 && failing.error == "Could not reach the server. Check your connection." && failing.begin() && failing.error == nil
      && !old.more && !old.begin() && ShowMore().more == false && ShowMore().token != ShowMore().token
      && ShowMore.fresh([Row(id: 3), Row(id: 4), Row(id: 4), Row(id: 5)], known: [Row(id: 1), Row(id: 3)]).map(\.id) == [4, 5]
      && CaseworkWords.showMore("hours") == "Show more hours" && CaseworkWords.added(3) == "3 more shown." && CaseworkWords.added(0) == "No more to show."
      && CaseworkWords.counted("Hours logged", shown: 200, total: 431) == "Hours logged (200 of 431)"
      && CaseworkWords.counted("Hours logged", shown: 431, total: 431) == "Hours logged (431)" && CaseworkWords.counted("Hours logged", shown: 4, total: nil) == "Hours logged (4)",
      "Show more: the next page starts after the rows listed, one fetch at a time, an empty page or an older server ends it, a failure keeps the button, a row is never listed twice, and the words")

// Closed sessions.
let closed = read(ClosedSessionsReply.self, """
{"ok":true,"sessions":[
 {"id":41,"start_at":"2026-12-28 09:00:00","end_at":"2026-12-28 10:00:00","status":"Completed","client_id":7,"client":"Ada Example","user_id":2,"instructor":"Sam Teacher",
  "track_id":5,"track_title":"Screen reader training","location":null,"is_remote":true,"notes":null,"group_uid":null,"checked_in_at":"2026-12-28 09:02:00",
  "client_time":"10:00 AM EST","note_pending":true,"can_write_note":true,"work_log_id":88},
 {"id":40,"start_at":"2026-12-27 13:00:00","end_at":"2026-12-27 14:00:00","status":"No Show","client_id":8,"client":"Ben Sample","user_id":2,"instructor":null,
  "track_id":null,"track_title":null,"location":"Main office","is_remote":false,"notes":"Called twice.","group_uid":null,"checked_in_at":null,
  "client_time":null,"note_pending":false,"can_write_note":false,"work_log_id":null},
 {"start_at":"no id"}],
 "total":120,"limit":50,"offset":0,"more":true,"statuses":["Completed","No Show","Cancelled"],"offices":[{"id":1,"name":"North"},{"id":2,"name":"South"}],
 "filtered":true,"empty_text":"No closed sessions match."}
""")
let bare = read(ClosedSessionsReply.self, #"{"ok":true,"sessions":[]}"#)
var filters = ClosedFilters()
let none = filters.query(offset: 0)
filters.clientId = 7; filters.officeId = 2; filters.status = "No Show"; filters.from = "2026-12-01"; filters.to = "2026-12-31"; filters.mine = true
check(closed?.sessions.map(\.id) == [41, 40] && closed?.total == 120 && closed?.more == true && closed?.offset == 0 && closed?.filtered == true
      && closed?.emptyText == "No closed sessions match." && closed?.offices.map(\.name) == ["North", "South"] && closed?.statuses == ["Completed", "No Show", "Cancelled"]
      && closed?.sessions[0].spoken(when: "Dec 28, 9:00 AM to 10:00 AM", checkedIn: "9:02 AM")
          == "Ada Example, Completed, Dec 28, 9:00 AM to 10:00 AM, client's time 10:00 AM EST, with Sam Teacher, Screen reader training, Remote, checked in at 9:02 AM, Note not written yet"
      && closed?.sessions[1].spoken(when: "Dec 27, 1:00 PM to 2:00 PM", checkedIn: nil) == "Ben Sample, No Show, Dec 27, 1:00 PM to 2:00 PM, Main office, Session notes: Called twice."
      && closed?.sessions[0].canWriteNote == true && closed?.sessions[0].workLogId == 88 && closed?.sessions[1].trackId == nil && closed?.sessions[1].canWriteNote == false
      && bare?.sessions.isEmpty == true && bare?.emptyText == "No closed sessions yet." && bare?.more == nil && bare?.offices.isEmpty == true && bare?.statuses.count == 3
      && none.isEmpty && ClosedFilters().isEmpty && !filters.isEmpty
      && filters.query(offset: 50) == ["client_id": "7", "office_id": "2", "status": "No Show", "from": "2026-12-01", "to": "2026-12-31", "mine": "1", "offset": "50"]
      && ClosedFilters.fieldName("from") == "From" && ClosedFilters.fieldName("office_id") == "Office" && ClosedFilters.fieldName("client_id") == nil
      && CaseworkWords.closedCount(1) == "1 closed session." && CaseworkWords.closedCount(120) == "120 closed sessions.",
      "closed sessions: the reply is read row by row (a row with no id is left out), a row is one sentence in the screen's order, and the filters are sent by the server's names")

// Several ended sessions at once.
let choices = read(CloseSessionsChoices.self, """
{"ok":true,"sessions":[{"id":31,"client_id":7,"client":"Ada Example","start_at":"2026-12-29 09:00:00","end_at":"2026-12-29 10:00:00","label":"Ada Example, Tue Dec 29, 9:00 AM"},
 {"id":32,"client_id":8,"client":"Ben Sample","start_at":"2026-12-29 11:00:00","end_at":"2026-12-29 12:00:00","label":"Ben Sample, Tue Dec 29, 11:00 AM"}],
 "offered":true,"title":"Record several as no-show or cancelled","sessions_label":"Sessions","to_label":"Record them as",
 "to_choices":[{"value":"No Show","label":"No show"},{"value":"Cancelled","label":"Cancelled"}],"to_default":"No Show",
 "button":"Record the chosen sessions","confirm":"Record the chosen sessions? Each client's counselor is emailed about a no-show."}
""")
let oneChoice = read(CloseSessionsChoices.self, #"{"ok":true,"sessions":[{"id":31,"label":"Ada Example, Tue Dec 29, 9:00 AM"}],"offered":false}"#)
let result = read(CloseSessionsResult.self, """
{"ok":true,"recorded":1,"recorded_ids":[31],"to":"No Show","skipped":[{"id":32,"name":"Ben Sample, Tue Dec 29, 11:00 AM","why":"Its outcome was already recorded."},
 {"id":33,"name":"Session #33","why":"It is not on your caseload."}],"message":"1 session recorded as No Show. 2 could not be recorded."}
""")
let refusal: [String: Any] = ["ok": false, "error": "Nothing was recorded: 1 could not be (already recorded, or not on your caseload).", "recorded": 0,
                              "skipped": [["id": 32, "name": "Ben Sample, Tue Dec 29, 11:00 AM", "why": "Its outcome was already recorded."]]]
check(choices?.offered == true && choices?.sessions.map(\.id) == [31, 32] && choices?.sessions[0].label == "Ada Example, Tue Dec 29, 9:00 AM"
      && choices?.title == CaseworkWords.bulkTitle && choices?.button == CaseworkWords.bulkButton && choices?.confirm == CaseworkWords.bulkConfirm
      && choices?.sessionsLabel == "Sessions" && choices?.toLabel == "Record them as" && choices?.toChoices.map(\.value) == ["No Show", "Cancelled"]
      && choices?.toChoices.map(\.label) == ["No show", "Cancelled"] && choices?.toDefault == "No Show"
      && oneChoice?.offered == false && oneChoice?.toChoices.count == 2 && oneChoice?.toDefault == "No Show" && oneChoice?.confirm == CaseworkWords.bulkConfirm
      && read(CloseSessionsChoices.self, #"{"ok":true,"sessions":[],"offered":true}"#)?.offered == false
      && result?.recorded == 1 && result?.skipped.count == 2
      && CloseSessionsResult.said(result?.message ?? "", skipped: result?.skipped ?? [])
          == "1 session recorded as No Show. 2 could not be recorded. Ben Sample, Tue Dec 29, 11:00 AM: Its outcome was already recorded. Session #33: It is not on your caseload."
      && CloseSessionsResult.said("Nothing was recorded: 1 could not be (already recorded, or not on your caseload).", skipped: CloseSessionsResult.skipped(inRefusal: refusal))
          == "Nothing was recorded: 1 could not be (already recorded, or not on your caseload). Ben Sample, Tue Dec 29, 11:00 AM: Its outcome was already recorded."
      && CloseSessionsResult.skipped(inRefusal: ["ok": false]).isEmpty && CloseSessionsResult.line(.init(name: "Session #9", why: "")) == "Session #9.",
      "several sessions at once: the form's words, choices and confirmation are the server's, it is offered only when the server offers it, and each session left out is said with why, after a result or a refusal")

// Practice updates and feedback; homework drafted from a note.
let practice = read(PracticeReply.self, """
{"ok":true,"client_id":7,"client_name":"Ada Example","homework_id":null,"homework_title":null,"updates":[
 {"id":9,"homework_id":3,"homework_title":"Practice headings","minutes":20,"difficulty":"Hard","notes":"Got stuck on tables.","created_at":"2026-12-28 18:00:00",
  "line":"20 minutes — Hard","staff_feedback":"Try the table commands first.","feedback_at":"2026-12-29 08:00:00","feedback_by":"Sam Teacher"},
 {"id":8,"homework_id":3,"homework_title":"Practice headings","minutes":10,"difficulty":"Easy","notes":"","created_at":"2026-12-27 18:00:00",
  "line":"10 minutes — Easy","staff_feedback":null,"feedback_at":null,"feedback_by":null}],
 "total":2,"limit":50,"offset":0,"more":false,"note":"Client reports do not mark homework complete.","empty_text":"No practice updates for this client yet.",
 "feedback_label":"Feedback for the client","feedback_max":2000}
""")
let saved = read(PracticeFeedbackReply.self, """
{"ok":true,"id":8,"message":"Feedback saved. The client sees it in their portal.","update":{"id":8,"homework_id":3,"homework_title":"Practice headings","minutes":10,
 "difficulty":"Easy","notes":"","created_at":"2026-12-27 18:00:00","line":"10 minutes — Easy","staff_feedback":"Well done","feedback_at":"2026-12-29 09:00:00","feedback_by":"Sam Teacher"}}
""")
let draft = read(HomeworkDraft.self, """
{"ok":true,"track_id":5,"note_id":77,"title":"Practice table navigation","instructions":"Open the sample page.\\nMove by row.","minutes":20,"due_days":7,"due_date":"2027-01-07",
 "usage_id":12,"warning":"The draft still uses “she”. Change it to “the client” before assigning.",
 "message":"Draft from the note \\"Session 4\\": review and change it before assigning. The AI suggests it is due in 7 days. Nothing is saved until you choose Assign."}
""")
let plainDraft = read(HomeworkDraft.self, #"{"ok":true,"title":"T","instructions":"I","due_days":0,"due_date":null,"warning":null,"message":"Draft from the note \"S\": review and change it before assigning. Nothing is saved until you choose Assign."}"#)
check(practice?.updates.map(\.id) == [9, 8] && practice?.more == false && practice?.total == 2 && practice?.feedbackMax == 2000
      && practice?.note == CaseworkWords.practiceNote && practice?.emptyText == CaseworkWords.practiceEmpty && practice?.feedbackLabel == CaseworkWords.feedbackLabel
      && practice?.updates[0].spoken(reported: "Dec 28, 2026", feedbackWhen: "Dec 29, 2026 at 8:00 AM")
          == "Practice headings, 20 minutes — Hard, reported Dec 28, 2026. Got stuck on tables. Feedback: Try the table commands first. By Sam Teacher, Dec 29, 2026 at 8:00 AM."
      && practice?.updates[1].spoken(reported: "Dec 27, 2026", feedbackWhen: nil) == "Practice headings, 10 minutes — Easy, reported Dec 27, 2026. No feedback yet."
      && practice?.updates[0].feedbackButton == "Update feedback" && practice?.updates[1].feedbackButton == "Give feedback"
      && practice?.updates[1].feedbackButtonName(reported: "Dec 27, 2026") == "Give feedback on Practice headings, reported Dec 27, 2026"
      && practice?.updates[1].notes == nil && practice?.updates[1].feedbackBy == nil
      && saved?.message == CaseworkWords.feedbackSaved && saved?.update?.staffFeedback == "Well done" && saved?.update?.id == 8
      && draft?.title == "Practice table navigation" && draft?.instructions == "Open the sample page.\nMove by row." && draft?.dueDate == "2027-01-07"
      && draft?.said == "Draft from the note \"Session 4\": review and change it before assigning. The AI suggests it is due in 7 days. Nothing is saved until you choose Assign. The draft still uses “she”. Change it to “the client” before assigning."
      && plainDraft?.dueDate == nil && plainDraft?.warning == nil && plainDraft?.said.hasSuffix("Nothing is saved until you choose Assign.") == true,
      "homework: a practice update is one sentence with its feedback, its button says Give or Update, the saved update comes back, and an AI draft carries its title, instructions, due date, the server's sentence and its warning")

// A referral, an invoice, client requests, a note's versions.
let preview = read(InvoicePreview.self, """
{"ok":true,"track_id":5,"track_title":"Screen reader training","client_id":7,"client_name":"Ada Example","summary":"Unbilled: 3.50 hours and 12 miles, $262.50.","billable":true,
 "can_generate":true,"button":"Generate invoice","confirm":"Create a draft invoice for $262.50 from this track's unbilled work?","billable_total":262.5,"unbilled_total":262.5,
 "billable_hours":3.5,"billable_mileage":12,"billable_expenses":0,"invoiced_amount":0,"submitted_amount":0,"no_charge":false}
""")
let noBilling = read(InvoicePreview.self, #"{"ok":true,"summary":"Nothing unbilled.","billable":false,"can_generate":false,"button":"Generate invoice","confirm":""}"#)
let made = read(GeneratedInvoice.self, #"{"ok":true,"id":19,"invoice_number":"INV-2026-0019","total_amount":262.5,"message":"Draft invoice INV-2026-0019 created. Review it, then submit it."}"#)
let versions = read(NoteVersionsReply.self, """
{"ok":true,"note_id":77,"client_id":7,"subject":"Session 4","created_at":"2026-12-20 10:00:00","versions":[
 {"id":3,"subject":"Session 4","note_type":"Session","note_format":"SOAP","body":"Earlier text.","written_at":"2026-12-20 10:00:00","written_by":"Sam Teacher",
  "replaced_at":"2026-12-21 09:00:00","replaced_by":"Sam Teacher","line":"Written Dec 20, 2026, 10:00 AM by Sam Teacher · replaced Dec 21, 2026, 9:00 AM by Sam Teacher · Session"}],
 "total":1,"heading":"Earlier versions (1)"}
""")
let body = ReferralEntry.body(name: "  Cy Newcomer ", reason: " Asked at the fair\n")
check(ReferralEntry.problem(name: "  ")?.message == "Who is the referral for?" && ReferralEntry.problem(name: " ")?.field == "Name" && ReferralEntry.problem(name: "Cy") == nil
      && body["name"] as? String == "Cy Newcomer" && body["reason"] as? String == "Asked at the fair" && body.count == 2
      && ReferralEntry.fieldName("name") == "Name" && ReferralEntry.fieldName("reason") == "Reason" && ReferralEntry.fieldName("x") == nil
      && read(CaseworkMessage.self, #"{"ok":true,"id":4,"task_created":true,"message":"Referral created for Cy Newcomer."}"#)?.message == "Referral created for Cy Newcomer."
      && read(CaseworkMessage.self, #"{"ok":true,"message":""}"#)?.message == nil
      && preview?.canGenerate == true && preview?.summary == "Unbilled: 3.50 hours and 12 miles, $262.50." && preview?.button == "Generate invoice"
      && preview?.confirm == "Create a draft invoice for $262.50 from this track's unbilled work?" && noBilling?.canGenerate == false
      && read(InvoicePreview.self, #"{"ok":true,"summary":"x"}"#)?.canGenerate == false
      && made?.id == 19 && made?.invoiceNumber == "INV-2026-0019" && made?.message == "Draft invoice INV-2026-0019 created. Review it, then submit it."
      && RequestClosing.offered(2) && !RequestClosing.offered(1) && CaseworkWords.closeChoices == ["Done", "Declined"]
      && RequestClosing.publishName(client: "Ada Example", type: "Copy of records") == "Publish a copy to the portal for Ada Example, copy of records request"
      && RequestClosing.choice(client: "Ada Example", type: "Appointment", sent: "Dec 28, 2026") == "Ada Example, Appointment, Dec 28, 2026"
      && versions?.heading == "Earlier versions (1)" && versions?.versions.first?.body == "Earlier text." && versions?.subject == "Session 4"
      && versions?.versions.first?.line.hasPrefix("Written Dec 20, 2026") == true && CaseworkWords.earlierVersions(2) == "Earlier versions (2)",
      "a referral is checked and sent trimmed, an invoice is offered only when the server says it can be made and uses its button and question, requests are closed together only when more than one can be, and a note's versions are read")

// AI quality, a signature, attendance, an AI warning.
let quality = read(AIQualityReply.self, """
{"ok":true,"requests":[
 {"id":12,"feature":"homework_draft","created_at":"2026-12-29 10:00:00","outcome":"Succeeded","cut_off":false,"title":"#12 homework_draft — 2026-12-29 10:00:00 — Succeeded",
  "provider":"anthropic","model":"m","chars_in":900,"chars_out":400,"detail":"anthropic / m; 900 input characters, 400 output characters.","rating":"Helpful","comment":"Clear."},
 {"id":11,"feature":"note","created_at":"2026-12-28 10:00:00","outcome":"Unknown","cut_off":false,"title":"#11 note — 2026-12-28 10:00:00 — Unknown",
  "provider":"","model":"","chars_in":10,"chars_out":0,"detail":" / ; 10 input characters, 0 output characters.","rating":null,"comment":""}],
 "intro":"Newest 100 AI requests across the organization. Historical outcomes may be unknown.","ratings":["Helpful","Incorrect","Missing information","Accessibility issue"],
 "rating_label":"Rating","comment_label":"Feedback (no client information)","comment_max":1000,"button":"Save feedback","is_admin":true,
 "summary":["note: 4 calls, 0 failures, 0 cut off, 1 with no recorded outcome; mean provider time: 900 ms"],"staff_feedback":["note #11 — Incorrect: Wrong date"]}
""")
let ownQuality = read(AIQualityReply.self, #"{"ok":true,"requests":[],"intro":"Newest 100 AI requests made by you.","is_admin":false}"#)
let signature = read(WorkLogSignature.self, """
{"ok":true,"id":88,"track_id":5,"signed_name":"Ada Example","text":"Signed by Ada Example (work log #88).","alt":"Handwritten signature of Ada Example, as drawn on the work log",
 "name":"signature-88.png","mime":"image/png","data":"iVBORw0KGgo="}
""")
check(quality?.requests.map(\.id) == [12, 11] && quality?.isAdmin == true && quality?.summary.count == 1 && quality?.staffFeedback == ["note #11 — Incorrect: Wrong date"]
      && quality?.ratings.count == 4 && quality?.commentMax == 1000 && quality?.button == "Save feedback" && quality?.ratingLabel == "Rating"
      && quality?.requests[0].spoken == "#12 homework_draft — 2026-12-29 10:00:00 — Succeeded. anthropic / m; 900 input characters, 400 output characters. Rated Helpful. Feedback: Clear."
      && quality?.requests[0].rateButton == "Change rating" && quality?.requests[0].rateButtonName == "Change the rating of AI request #12"
      && quality?.requests[1].rating == nil && quality?.requests[1].rateButton == "Rate" && quality?.requests[1].rateButtonName == "Rate AI request #11"
      && quality?.requests[1].spoken.hasSuffix("0 output characters. Not rated yet.") == true
      && CaseworkWords.sentences(["One", " ", "Two.", "Three?"]) == "One. Two. Three?"
      && ownQuality?.isAdmin == false && ownQuality?.summary.isEmpty == true && ownQuality?.ratings.count == 4 && ownQuality?.commentLabel == CaseworkWords.commentLabel
      && signature?.text == "Signed by Ada Example (work log #88)." && signature?.alt == "Handwritten signature of Ada Example, as drawn on the work log"
      && signature?.imageData?.count == 8 && read(WorkLogSignature.self, #"{"ok":true,"data":""}"#)?.imageData == nil
      && CaseworkWords.attendance(present: ["Ada", "Ben"], absent: ["Cy"]) == "Present: Ada, Ben. Absent: Cy."
      && CaseworkWords.attendance(present: [], absent: ["Cy"]) == "Present: nobody. Absent: Cy." && CaseworkWords.attendance(present: ["Ada"], absent: []) == "Present: Ada."
      && CaseworkNotes.notice("Incomplete.", warning: " The draft still uses “he”. ") == "Incomplete. The draft still uses “he”."
      && CaseworkNotes.notice(nil, warning: "W.") == "W." && CaseworkNotes.notice("N.", warning: nil) == "N." && CaseworkNotes.notice(nil, warning: " ") == nil
      && CaseworkNotes.added("2 hours are already logged.") == " 2 hours are already logged." && CaseworkNotes.added(nil) == "" && CaseworkNotes.added(" ") == "",
      "AI quality is read with what only an administrator gets, a signature gives its picture, its words and its name for VoiceOver, attendance reads as the website's line, and an AI warning follows the notice it comes with")
'''
with tempfile.TemporaryDirectory(prefix='cms-449casework-') as _cwtmp:
    (Path(_cwtmp) / 'main.swift').write_text('import Foundation\n' + _cwrun)
    (Path(_cwtmp) / 'CaseworkRules.swift').write_text(_cwrules)
    subprocess.run(['swiftc', '-module-cache-path', str(Path(_cwtmp) / 'm'), str(Path(_cwtmp) / 'main.swift'), str(Path(_cwtmp) / 'CaseworkRules.swift'),
                    '-o', str(Path(_cwtmp) / 't')], check=True)
    _cwran = subprocess.run([str(Path(_cwtmp) / 't')], capture_output=True, text=True)
    print(_cwran.stdout, end='')
    static_check(_cwran.returncode == 0 and _cwran.stdout.count('PASS: ') == 6,
                 '4.49.0 (casework): paging, closed sessions, several sessions at once, practice and homework drafts, a referral, an invoice, requests, versions, AI quality, a signature and an AI warning, compiled and run as the apps run them')
# 4.49.1: the warning about an AI draft's wording (the draft still says he or she after one more try) is shown and said once
# on the older drafts too, as the 4.49.0 drafts show theirs: note clean-up, Format with AI, the case summary, a report's
# cover message, its barriers and recommendations, and the device justification. iPhone and Mac (the same screens).
_dw = {n: (root / 'ios/Sources' / n).read_text() for n in ('ClientsView.swift', 'TrackDetailView.swift', 'ProcurementView.swift', 'Parity437.swift', 'CaseworkViews.swift', 'CaseworkRules.swift')}
_dwnote = _dw['ClientsView.swift']
_dwcleanup = swift_func(_dwnote, 'private func cleanup() async {')
_dwformat = swift_func(_dwnote, 'private func formatWithAI() async {')
_dwcase = swift_decl(_dwnote, 'struct AICaseSummarySheet: View')
_dwreport = _dw['TrackDetailView.swift']
_dwintro = swift_func(_dwreport, 'private func draftIntro() async {')
_dwsections = swift_func(_dwreport, 'private func draftSections() async {')
_dwjust = swift_func(_dw['ProcurementView.swift'], 'private func draftJustification() async {')
_dwlabel = swift_decl(_dw['CaseworkViews.swift'], 'struct DraftWarningLabel: View')
_dwai = php('inc/ai.php')
static_check('Label(warning, systemImage: "exclamationmark.triangle").font(.callout.weight(.semibold))' in _dwlabel and 'accessibilityHidden' not in _dwlabel
             # Clean up with AI: above the Note box; said once with the result; gone with the original restored.
             and 'cleanupWarning = CaseworkNotes.notice(nil, warning: r.warning)' in _dwcleanup
             and 'Restore my original text puts back what you wrote." + CaseworkNotes.added(r.warning))' in _dwcleanup and announced_once(_dwcleanup)
             and _dwnote.index('DraftWarningLabel(warning: cleanupWarning)') < _dwnote.index('ParagraphField("Note (required)", text: $body_, lines: 5...12, caption: false)')
             and 'beforeCleanup = nil\n                                cleanupWarning = nil' in _dwnote
             # Format with AI: the warning ends the server's sentence (said once with it) and is shown above the sections.
             and 'formatWarning = CaseworkNotes.formatWarning(message: r.message, warning: r.warning)' in _dwformat
             and 'announce(CaseworkNotes.said(r.message ?? "Formatted as \\(noteFormat) — review each section, then save.' in _dwformat and ', warning: formatWarning))' in _dwformat
             and _dwnote.index('if structured { DraftWarningLabel(warning: formatWarning) }') < _dwnote.index('ParagraphField(i < labels.count ? labels[i] : "Section \\(i + 1)", text: $sections[i]')
             and 'sectionsBefore = nil\n                                formatWarning = nil' in _dwnote and 'noteFormat = r.format\n            // 4.49.1' in _dwnote
             and 'sectionsBefore = nil\n            cleanupWarning = nil\n            formatWarning = nil' in _dwnote
             and 'var warning: String? = nil }' in _dw['Parity437.swift']
             and "'message' => 'Formatted as ' . $fmt" in php('inc/client_ai.php') and ". (!empty($res['gender_warning']) ? ' ' . $res['gender_warning'] : '')];" in php('inc/client_ai.php')
             and "return 'The draft still uses ' . implode(', ', $words)" in _dwai and 'static let warningStart = "The draft still uses "' in _dw['CaseworkRules.swift']
             # The case summary: above the summary, said with "Summary drafted".
             and 'warning = CaseworkNotes.notice(nil, warning: r.warning)' in _dwcase
             and ': "Summary drafted. Review and edit before saving.") + CaseworkNotes.added(r.warning))' in _dwcase
             and _dwcase.index('DraftWarningLabel(warning: warning)') < _dwcase.index('ParagraphField("Case summary", text: $draft, lines: 8...30)')
             # A report's cover message, and its barriers and recommendations: each above its boxes, said with its result.
             and 'introWarning = CaseworkNotes.notice(nil, warning: r.warning)\n            announce(said + CaseworkNotes.added(r.warning))' in _dwintro and announced_once(_dwintro)
             and 'sectionsWarning = CaseworkNotes.notice(nil, warning: r.warning)\n            announce(said + CaseworkNotes.added(r.warning))' in _dwsections and announced_once(_dwsections)
             and _dwreport.index('DraftWarningLabel(warning: introWarning)') < _dwreport.index('CaptionedField(label: "Personal message (optional)", text: $intro, lines: 2...6, hint: placeholderWarning')
             and _dwreport.index('DraftWarningLabel(warning: sectionsWarning)') < _dwreport.index('CaptionedField(label: "Barriers (optional)", text: $barriers')
             and all('var warning: String? = nil' in swift_decl(_dwreport, 'struct %s: Decodable' % s) for s in ('ReportIntroDraft', 'ReportSectionsDraft'))
             # The device justification: one notice under the box (with "incomplete" and "shorten it"), said once.
             and 'draftNotice = CaseworkNotes.notice(draftNotice, warning: r.warning)\n            said += CaseworkNotes.added(r.warning)' in _dwjust
             and _dwjust.index('said += CaseworkNotes.added(r.warning)') < _dwjust.index('announce(said)') and _dwjust.count('announce(said)') == 1
             and 'let shortened: Bool?; var warning: String? = nil }' in _dw['ProcurementView.swift']
             # The server sends it with each of them.
             and api_case('ai_draft').count("'warning' => ") >= 5 and "'warning' => $jr['gender_warning'] ?? null" in api_case('ai_draft')
             and "'warning' => $sec['gender_warning'] ?? null" in api_case('ai_draft')
             # The structured note generator (also for a recording): the server puts its warning first among the things to double-check, which the note form lists.
             and "if (!empty($res['gender_warning'])) array_unshift($questions, $res['gender_warning']);" in _dwai
             and 'questions = r.questions' in _dwnote and 'ForEach(questions, id: \\.self) { q in\n                            Label(q, systemImage: "questionmark.circle").font(.callout)' in _dwnote,
             '4.49.1: an AI draft\'s warning about its wording is shown just above the draft and said once with its result on the older drafts too: note clean-up, Format with AI, the case summary, a report\'s cover message, its barriers and recommendations, and the device justification (in its one notice); the note generator\'s is first among the things to double-check')
_dwrun = r'''
func check(_ ok: Bool, _ label: String) { if !ok { print("FAIL: " + label); exit(1) }; print("PASS: " + label) }
func read<T: Decodable>(_ type: T.Type, _ json: String) -> T? {
    let decoder = JSONDecoder()
    decoder.keyDecodingStrategy = .convertFromSnakeCase
    return try? decoder.decode(type, from: Data(json.utf8))
}
// The server's two sentences (inc/ai.php, ai_gendered_warning): for a note, and for a report or letter.
let noteWarning = "The draft still uses he, her: change it to \"the client\" or \"the clinician\" before saving."
let docWarning = "The draft still uses his: change it to the client's name, \"the client\" or \"the clinician\" before you use it."
func quoted(_ s: String) -> String { String(data: try! JSONSerialization.data(withJSONObject: [s]), encoding: .utf8)!.dropFirst().dropLast().description }
let w = quoted(docWarning)
// Each reply as public/api.php sends it for ai_draft: with the warning, with null (nothing to change), and from a server before it sent one.
let cleaned = read(AIDraftResponse.self, #"{"ok":true,"text":"The client opened mail.","truncated":false,"warning":\#(quoted(noteWarning))}"#)
let intro = read(ReportIntroDraft.self, #"{"ok":true,"text":"Dear counselor","truncated":false,"placeholder_warning":null,"warning":\#(w)}"#)
let sections = read(ReportSectionsDraft.self, #"{"ok":true,"barriers":"B","recommendations":"R","truncated":false,"warning":\#(w)}"#)
let just = read(JustificationDraftReply.self, #"{"ok":true,"text":"Typed\n\nDraft","draft":"Draft","truncated":false,"shortened":false,"warning":\#(w)}"#)
check(cleaned?.warning == noteWarning && cleaned?.text == "The client opened mail."
      && intro?.warning == docWarning && intro?.placeholderWarning == nil && sections?.warning == docWarning && sections?.barriers == "B"
      && just?.warning == docWarning && just?.draft == "Draft"
      && read(AIDraftResponse.self, #"{"ok":true,"text":"T","truncated":false,"warning":null}"#).map { $0.warning == nil && $0.text == "T" } == true
      && read(AIDraftResponse.self, #"{"ok":true,"text":"T","truncated":false}"#).map { $0.warning == nil } == true
      && read(ReportIntroDraft.self, #"{"ok":true,"text":"T","truncated":false,"placeholder_warning":"P","warning":null}"#).map { $0.warning == nil && $0.placeholderWarning == "P" } == true
      && read(ReportIntroDraft.self, #"{"ok":true,"text":"T","truncated":false}"#).map { $0.warning == nil } == true
      && read(ReportSectionsDraft.self, #"{"ok":true,"barriers":"B","recommendations":"R","truncated":false,"warning":null}"#).map { $0.warning == nil } == true
      && read(ReportSectionsDraft.self, #"{"ok":true,"barriers":"B","recommendations":"R"}"#).map { $0.warning == nil } == true
      && read(JustificationDraftReply.self, #"{"ok":true,"text":"T","draft":"D","truncated":false,"shortened":false,"warning":null}"#).map { $0.warning == nil } == true
      && read(JustificationDraftReply.self, #"{"ok":true,"text":"T"}"#).map { $0.warning == nil && $0.draft == nil } == true,
      "the warning is read from each older draft's reply, and a reply with null or without it (an older server) is read as before")
// What is shown and what is said, built as the screens build them.
let formatted = "Formatted as BIRP — review each section, then save. Text left in the narrative box is saved after the sections under \"Narrative\" — clear that box if the sections already cover it."
let format = read(NoteFormatReply.self, #"{"ok":true,"format":"BIRP","sections":["a","b","c","d"],"message":\#(quoted(formatted + " " + noteWarning)),"truncated":false}"#)
let plainFormat = read(NoteFormatReply.self, #"{"ok":true,"format":"BIRP","sections":["a","b","c","d"],"message":\#(quoted(formatted)),"truncated":false}"#)
let laterFormat = read(NoteFormatReply.self, #"{"ok":true,"format":"BIRP","sections":["a","b","c","d"],"message":\#(quoted(formatted)),"warning":\#(quoted(noteWarning))}"#)
let shown = CaseworkNotes.formatWarning(message: format?.message, warning: format?.warning)
let laterShown = CaseworkNotes.formatWarning(message: laterFormat?.message, warning: laterFormat?.warning)
check(format?.sections.count == 4 && format?.warning == nil && shown == noteWarning
      && CaseworkNotes.said(format?.message ?? "", warning: shown) == formatted + " " + noteWarning
      && CaseworkNotes.formatWarning(message: plainFormat?.message, warning: plainFormat?.warning) == nil
      && CaseworkNotes.said(plainFormat?.message ?? "", warning: nil) == formatted
      && laterShown == noteWarning && CaseworkNotes.said(laterFormat?.message ?? "", warning: laterShown) == formatted + " " + noteWarning
      && CaseworkNotes.formatWarning(message: nil, warning: nil) == nil && CaseworkNotes.formatWarning(message: nil, warning: " ") == nil
      && noteWarning.hasPrefix(CaseworkNotes.warningStart) && docWarning.hasPrefix(CaseworkNotes.warningStart)
      && "Note cleaned up. Review it before saving." + CaseworkNotes.added(cleaned?.warning) == "Note cleaned up. Review it before saving. " + noteWarning
      && CaseworkNotes.notice(nil, warning: intro?.warning) == docWarning && CaseworkNotes.notice(nil, warning: nil) == nil
      && CaseworkNotes.notice("Incomplete: the AI stopped before the end. Review it closely.", warning: just?.warning) == "Incomplete: the AI stopped before the end. Review it closely. " + docWarning
      && "Justification drafted." + CaseworkNotes.added(nil) == "Justification drafted.",
      "Format with AI's warning is taken from the end of the server's sentence to be shown, and said once with it; the other drafts show the warning alone, or after the notice it joins, and add it once to what is said")
'''
_dwmodels = '\n'.join([between(_dwnote, 'struct AIDraftResponse: Decodable {', '\n}\n'),
                       next(l for l in _dw['Parity437.swift'].splitlines() if l.startswith('struct NoteFormatReply: Decodable {')),
                       next(l for l in _dw['ProcurementView.swift'].splitlines() if l.startswith('struct JustificationDraftReply: Decodable {')),
                       swift_decl(_dwreport, 'struct ReportIntroDraft: Decodable'), swift_decl(_dwreport, 'struct ReportSectionsDraft: Decodable')])
with tempfile.TemporaryDirectory(prefix='cms-4491warning-') as _dwtmp:
    (Path(_dwtmp) / 'main.swift').write_text('import Foundation\n' + _dwmodels + '\n' + _dwrun)
    (Path(_dwtmp) / 'CaseworkRules.swift').write_text(_dw['CaseworkRules.swift'])
    subprocess.run(['swiftc', '-module-cache-path', str(Path(_dwtmp) / 'm'), str(Path(_dwtmp) / 'main.swift'), str(Path(_dwtmp) / 'CaseworkRules.swift'),
                    '-o', str(Path(_dwtmp) / 't')], check=True)
    _dwran = subprocess.run([str(Path(_dwtmp) / 't')], capture_output=True, text=True)
    print(_dwran.stdout, end='')
    static_check(_dwran.returncode == 0 and _dwran.stdout.count('PASS: ') == 2,
                 '4.49.1: the older drafts\' replies and the words shown and said for their warning, compiled and run as the apps run them')
# 4.49.0 (the 2026-12-31 audit), Android: the same rules and the same words as the iPhone and Mac apps.
_adir449 = root / 'android/app/src/main/java/org/casemanagement/app'
_a449 = {str(p.relative_to(_adir449)): p.read_text() for p in sorted(_adir449.rglob('*.kt'))}
_swift449 = ''.join(_s449.values())
static_check('const val UNEXPECTED_REPLY = "Unexpected response from the server. Nothing was saved. Try again."' in _a449['Api.kt']
             and 'catch (e: Exception) { JSONObject().put(UNREADABLE, true) }' in _a449['Api.kt']
             and 'if (status in 200..299 && json.optBoolean(UNREADABLE)) throw ApiException(UNEXPECTED_REPLY, status, reply = JSONObject())' in _a449['Api.kt']
             and 'status in 200..299 && json.optBoolean(UNREADABLE) -> {' in _a449['Api.kt']
             and 'status >= 500 || status == 429 || json.optBoolean(UNREADABLE) -> break' in _a449['Api.kt']
             and 'fun outcomeUnknown(e: ApiException): Boolean = e.network || e.status in 502..504 || unreadableSuccess(e)' in _a449['ClientExtras.kt'],
             '4.49.0 (audit 1), Android: a reply that is not the server\'s JSON is never taken as a save: the form says so, the offline entry and the signature stay, and the retry key is kept')
static_check('fun signOutWarning(count: Int, withoutNote: Int): String? = when {' in _a449['Recording.kt']
             and _a449['ui/MoreScreen.kt'].count('recordingsSignOutWarning(api)') == 2 and _a449['ui/MoreScreen.kt'].count('recordingsGo') >= 3
             and 'recordingsGo' in _a449['ui/RootScreen.kt'] and 'recordingsGo' in _a449['ui/LoginScreen.kt'] and 'recordingsSignOutWarning(api)' in _a449['ui/SignaturesScreen.kt'],
             '4.49.0 (audit 2), Android: every way of signing out says first that the session recordings on the phone are deleted, and how many have no saved note')
static_check('r.str("sms_note")' in _a449['ui/ClientEditScreen.kt'] and "'sms_note'" in api_php
             and 'QueueRules.replyWarning(json)?.let { warned.add(' in _a449['Api.kt'] and 'fun replyWarning(reply: JSONObject): String? =' in _a449['OfflineEntries.kt'],
             '4.49.0 (audit 3, 4), Android: the server\'s note about a client\'s texts is said with the save, and so is its warning about an offline entry sent later')
static_check(all(('"%s"' % w) in _a449['ui/V435Helpers.kt'] and ('"%s"' % w) in _s449['ScheduleView.swift'] for w in (
                 'Completed offline — will sync when connected',
                 'The completion saved on this phone was not accepted by the server. Open Offline entries to read why. Discard it there to complete the session again.'))
             and 'if (item.optString("action") != "complete_session") continue' in _a449['ui/V435Helpers.kt'] and 'queuedSessionOutcomes(' in _a449['ui/ScheduleScreen.kt'],
             '4.49.0 (audit 5), Android: a session completed with no signal shows that on the schedule, in the iPhone\'s words, and is not offered again')
static_check('draft.Keep(if (mode == "new") noteDraftWithUpdates(' in _a449['ui/ClientsScreen.kt'] and 'return "Also restored: " +' in _a449['ui/Parity445A1.kt']
             and 'if (trackFromDraft && !noteDraftTrackUsable(noteTrack, active.map { it.optInt("id") })) noteTrack = 0' in _a449['ui/ClientsScreen.kt']
             and 'hours = ""; description = ""; miles = ""; sessionNote = ""; signature.clear(); signedName = ""' in _a449['ui/ClientsScreen.kt']
             and 'return " Also restored: \\(list)."' in _s449['SessionUpdates.swift']
             and all(('"%s"' % w) in _a449['ui/Parity445A1.kt'] and ('"%s"' % w) in _s449['SessionUpdates.swift'] for w in ('goal progress', 'follow-up tasks', 'suggested hours')),
             '4.49.0 (audit 6), Android: the reviewed goal progress, follow-up tasks and suggested hours are kept in the note\'s own draft, put back with it and said in the iPhone\'s words')
static_check('stampFormat("yyyy-MM-dd HH:mm:ss", java.util.TimeZone.getTimeZone(siteZone)).parse(it)' in _a449['ui/Common.kt']
             and 'parseServer(s, phoneZone, siteZone)?.let { stampFormat(WHEN_FORMAT, phoneZone).format(it) }' in _a449['ui/Common.kt']
             and _a449['ui/NewSessionScreen.kt'].count('siteDateTime(date, it)') == 2 and 'phoneDateTime(' in _a449['ui/NewSessionScreen.kt']
             and 'siteDateTime(date, it)' in _a449['ui/GroupSessions.kt'] and 'siteDateTime(date, t ?: "09:00")' in _a449['ui/ProgramsScreens.kt']
             and 'return siteDateTime(day, time, phoneZone, siteZone)' in _a449['ui/V435Helpers.kt'] and 'phoneDay(it.startAt)' in _a449['ui/ScheduleScreen.kt']
             and 'unitTests.all { it.systemProperty("user.timezone", "America/Chicago") }' in (root / 'android/app/build.gradle.kts').read_text(),
             '4.49.0 (audit 9), Android: a session\'s time is shown in the phone\'s own zone and a time typed there is sent in the site\'s, as the iPhone and Mac apps do')
static_check(all('"%s" to "%s"' % z in between(_a449['ClientExtras.kt'], 'val CLIENT_TIME_ZONES = listOf(', '\n)\n') for z in _zones449)
             and between(_a449['ClientExtras.kt'], 'val CLIENT_TIME_ZONES = listOf(', '\n)\n').count(' to ') == 10
             and 'const val CLIENT_ZONE_LABEL = "Time zone for the client\'s emails and portal"' in _a449['ClientExtras.kt']
             and 'const val CLIENT_ZONE_USUAL = "The state\'s usual zone, or the office\'s"' in _a449['ClientExtras.kt']
             and 'Choice(org.casemanagement.app.CLIENT_ZONE_LABEL, zone, org.casemanagement.app.clientZoneChoices(c.str("time_zone"))) { zone = it }' in _a449['ui/ClientEditScreen.kt']
             and 'if (zoneChanged && usState.isNotEmpty()) b.put("time_zone", zone)' in _a449['ui/ClientEditScreen.kt']
             and 'if (usState.isEmpty() && (stateRequired || zoneChanged)) "state" to CLIENT_STATE_NEEDED' in _a449['ui/ClientEditScreen.kt']
             and all('"State: choose the state the client lives in. It sets their time zone for reminders and texts."' in t for t in (_a449['ui/Parity445A1.kt'], _edit449)),
             '4.49.0 (audit 11), Android: the client\'s time zone is a plain choice in the client form, with the website\'s own name and choices, sent only when changed and with the state')
static_check('const val CUT_SHORT_TITLE = "A recording ended early"' in _a449['Recording.kt'] and '"A recording ended early"' in _swift449
             and ' ended early because the app closed. $kept of it is kept. It is under My account, Recordings on this phone."' in _a449['Recording.kt']
             and '"$count of your recordings ended early because the app closed. What was recorded is kept. They are under My account, Recordings on this phone."' in _a449['Recording.kt']
             and '\\(count) of your recordings ended early because the app closed. What was recorded is kept. "' in _s449['SessionRecording.swift']
             and 'closedEarlyUntold = true' in _a449['Recording.kt'] and '.filter { save(it.copy(closedEarlyUntold = false)) }' in _a449['Recording.kt']
             and 'CutShortNotice(api, waiting = hidden || handedOver || api.reauthRequired)' in _a449['ui/RootScreen.kt']
             and _a449['ui/RootScreen.kt'].count('.takeCutShort(') == 1,
             '4.49.0 (audit 17), Android: a recording the app closed on is told once when the app is next open, in the iPhone\'s words, never over the app lock')
static_check(all(w in _a449['Recording.kt'] and w in _s449['SessionRecording.swift'] for w in (
                 '"A note from this recording was already saved. Write another note from it?"', '"Write another"'))
             and 'if (m.noteSaved) another = m else writeNote(m)' in _a449['ui/RecordingScreens.kt'] and 'if (!m.noteSaved && api.recordingAllowed)' not in _a449['ui/RecordingScreens.kt'],
             '4.49.0 (audit 18), Android: a recording whose note is saved still offers Write the note, asked about first in the iPhone\'s words')
static_check('fun microphoneLine(name: String): String = "Microphone: $name."' in _a449['Recording.kt'] and '"Microphone: \\(name)."' in _s449['SessionRecording.swift']
             and 'fun changedMessage(name: String): String = "Now recording from $name."' in _a449['Recording.kt'] and '"Now recording from \\(name)."' in _s449['SessionRecording.swift']
             and '"Microphone: $own. The phone\'s own microphone is used so the sound in $headset stays at full quality."' in _a449['Recording.kt']
             and 'rec.setPreferredDevice(want?.let { w -> inputs.firstOrNull { it.id == w.id } })' in _a449['RecordingService.kt']
             and _a449['RecordingService.kt'].count('MicRules.changedMessage(') == 1
             and 'RecordingRules.consentText(api.recordingKeepDays, remember { RecordingService.consentMicrophone(context) })' in _a449['ui/RecordingScreens.kt']
             and not any(w in t for t in _a449.values() for w in ('startBluetoothSco', 'setCommunicationDevice', 'MODE_IN_COMMUNICATION')),
             '4.49.0 (audit 19), Android: the consent question names the microphone, the phone\'s own is asked for beside a Bluetooth headset (whose hands-free microphone is never switched on), and a change while recording is said once, by name')
_acomma449 = [n for n, t in _a449.items() if "replace(',', '.')" in t or 'replace(",", ".")' in t or 'period or comma' in t]
static_check(_acomma449 == [] and 'const val COMMA_SENTENCE = "Use a period for decimals, for example 12.50."' in _a449['Parsing.kt']
             and all('"^[0-9]{1,3}(,[0-9]{3})+(\\\\.[0-9]*)?$"' in t for t in (_a449['Parsing.kt'], _s449['CaseManagementApp.swift']))
             and 'fun number(s: String): Double? = plainNumber(s)?.toDoubleOrNull()' in _a449['ui/Common.kt']
             and 'val t = TypedNumber.plain(text) ?: return null' in _a449['SessionUpdates.kt']
             and 'val t = plainNumber(raw) ?: return null' in _a449['ui/Parity445A1.kt'] and 'val t = plainNumber(raw) ?: return null' in _a449['ui/Parity445A3.kt']
             and sum(t.count('commaProblem(') for t in _a449.values()) >= 28,
             '4.49.0 (audit 25), Android: hours, miles and money read a comma by the iPhone\'s rule, and any other comma is refused in the same sentence on its field (%s)' % _acomma449)
static_check('"Session completed — %.2f hours logged for %s.".format(java.util.Locale.US, hoursLogged, client)' in _a449['ui/ScheduleScreen.kt']
             and '"Session completed — %.2f hours logged for %@."' in _s449['ScheduleView.swift'] and "'hours_logged'" in api_php
             and 'sessionCompletedMessage(r.optDouble("hours_logged", 0.0), s.optString("client"), r.str("warning"))' in _a449['ui/ScheduleScreen.kt'],
             '4.49.0 (audit 26), Android: completing a session says the hours logged and for whom, in the iPhone\'s words')
static_check('"Expired or expiring within $it days"' in _a449['ui/DashboardScreen.kt'] and '"Expired or expiring within \\($0) days"' in _s449['DashboardView.swift']
             and '"No authorizations have expired or expire in the next $it days."' in _a449['ui/DashboardScreen.kt']
             and '"No authorizations have expired or expire in the next \\($0) days."' in _s449['DashboardView.swift']
             and '"No authorizations have expired or are ending soon."' in _a449['ui/DashboardScreen.kt'] and '"No authorizations have expired or are ending soon."' in _s449['DashboardView.swift']
             and '"Showing the $shown soonest of $total. Compliance lists them all."' in _a449['ui/DashboardScreen.kt']
             and 'r.intOrNull("auth_soon_days")?.takeIf { it > 0 }' in _a449['Parsing.kt'] and "'auth_soon_days'" in api_php,
             '4.49.0 (audit 28), Android: the dashboard says the days its authorization list covers, and says so when there are none, in the iPhone\'s words')
_status449 = _a449['ui/ScheduleScreen.kt'][_a449['ui/ScheduleScreen.kt'].index('api.call("set_session_status"'):]
static_check(0 < _status449.index('catch (e: ApiException)') < _status449.index('state.reload()'),
             '4.49.0 (audit 29), Android: the schedule is read again after a refused No Show or Cancelled, and the error stays')
# 4.49.0, Android: website pages in the app (inc/api_pages.php). The administration renderer draws a second family of pages.
_apg449 = (root / 'public/inc/api_pages.php').read_text()
_apm449, _aps449, _apu449 = _a449['PageModel.kt'], _a449['ui/AdminScreens.kt'], _a449['ui/PageScreens.kt']
_aall449 = '\n'.join(_a449.values())
static_check('ADMIN("admin", "admin_section", "admin_save", "section", "section")' in _apm449 and 'PAGE("page", "page_read", "page_save", "page", "page")' in _apm449
             and all(("case '%s': {" % a) in _apg449 for a in ('pages', 'page_read', 'page_save'))
             and all(_aall449.count(one) == 1 for one in ('fun AdminSectionScreen(', 'class AdminSectionModel', 'private fun AdminItems(', 'private fun AdminFormView(', 'private fun AdminFieldView(', 'private fun AdminTable('))
             and 'val answer = ask(api, form.family, form.family.save, body, AdminRules.saveWaitMs(form.section))' in _aps449 and _aps449.count('.family.save') == 1
             and 'val answer = ask(api, t.family, t.family.read, AdminRules.readBody(t), AdminRules.WAIT_MS)' in _aps449
             and 'if (f == PageFamily.ADMIN) PageAnswer(api.admin(action, body = body, waitMs = waitMs)) else api.page(action, body, waitMs)' in _aps449
             and 'it.arguments?.getInt("k") ?: 0, org.casemanagement.app.PageFamily.PAGE)' in _a449['ui/RootScreen.kt']
             and 'if (action.startsWith("admin_") || action in PageRules.ACTIONS) adminProofId?.let { conn.setRequestProperty("X-Admin-Proof", it) }' in _a449['Api.kt'],
             '4.49.0 (pages), Android: one renderer draws both families (admin_section / admin_save and page_read / page_save), told the family by the route, and nothing of it is copied')
static_check("'as_admin' => $asAdmin, 'admin_parts' => !$asAdmin && api_page_has_admin_parts($page)" in _apg449 and "api_bool($input['as_admin'] ?? false)" in _apg449
             and 'val asAdmin = family == PageFamily.PAGE && r.optBoolean("as_admin")' in _a449['AdminModel.kt'] and 'r.optBoolean("admin_parts")' in _a449['AdminModel.kt']
             and 'if (asAdmin && form.family == PageFamily.PAGE) body.put("as_admin", true)' in _a449['AdminModel.kt']
             and 'AdminRules.saveBody(form, action, entered.toMap(), asAdmin = page?.asAdmin == true)' in _aps449
             and 'const val ADMIN_PARTS = "Confirm it is you to see the administrator parts of this page"' in _apm449
             and _aps449.count('SecondaryButton(PageRules.ADMIN_PARTS,') == 1 and 'proved = { np -> noteProof(np); if (!loading) { partsAsked = true; load(api) } }' in _aps449
             and 'if (partsAsked) { if (page?.asAdmin == true) notice = PageRules.PARTS_SHOWN else fail(null, PageRules.PARTS_NOT_SHOWN) }' in _aps449
             and 'cancelled = { notice = AdminRules.PROOF_CANCELLED }' in _aps449,
             '4.49.0 (pages), Android: a page drawn with an administrator\'s powers sends as_admin with its saves, and one button confirms identity to show the administrator parts, then reads the page again and says what came of it')
_apwords449 = [w for w in (
    '"Confirm it is you to see the administrator parts of this page"', '"Confirmed. The administrator parts of this page are shown now."',
    '"The server did not show the administrator parts of this page. Try confirming again, or use the website."',
    '"The server sent a file, but it could not be saved on this device to open. Free some space, then ask for it again."',
    '"The connection was lost while the file was arriving, so it was not kept. Ask for it again."',
    '"The app locked before the page arrived, so it was not opened. Choose it again."', '"Download it again"', '"That page could not be opened."',
    '"Reports, billing and more"', '"Website pages in the app"', '"No more pages are available to your account."',
    'Parts of this page are shown only to an administrator who has just confirmed who they are. Enter your account password, then ',
    ' only. Confirming changes nothing by itself."') if w not in _apm449 or w not in _swift449]
static_check(_apwords449 == []
             and 'throw ApiException(PageRules.FILE_CUT_SHORT)' in _a449['PageFiles.kt'] and 'throw e as? ApiException ?: ApiException(PageRules.FILE_NOT_KEPT)' in _a449['PageFiles.kt']
             and 'if (locked) m.problem(PageRules.LOCKED_MEANWHILE)' in _aps449 and 'if (file != null && !locked) { m.downloaded = null; openDownloaded(context, file.file)' in _aps449
             and 'SecondaryButton("${PageRules.FILE_ONLY_AGAIN}: ${m.onlyFile}") { m.load(api) }' in _aps449,
             '4.49.0 (pages), Android: the page sentences are the iPhone\'s (the administrator parts, a file that was cut short or could not be kept, a page that arrived under the lock, a page that was only a file): %s' % _apwords449)
static_check("$node['family'] = 'admin';" in _apg449 and "$node['native'] = $section; $node['id'] = $id;" in _apg449
             and 'PageFamily.of(o.str("family"), family), native, if (native != null) o.optInt("id") else 0)' in _a449['AdminModel.kt']
             and 'val NATIVE = setOf("client", "track")' in _apm449
             and 'PageRules.Opens.RECORD -> if (link.native == "track") { if (trackAsked == 0 && link.nativeId > 0) trackAsked = link.nativeId } else openClientRecord(api, nav, link.nativeId)' in _aps449
             and 'PageRules.Opens.PAGE -> m.follow(api, link)' in _aps449
             and 'PageRules.Opens.SECTION -> if (to != null) nav.navigate(AdminNav.route(to, link.query, link.anchor))' in _aps449
             and 'nav.navigate(if (api.can("clients")) "client/$id" else pageRoute("client", mapOf("id" to id.toString())))' in _apu449
             and 'suspend fun trackOwner(api: Api, trackId: Int): Int = parseTracks(api.call("tracks")).firstOrNull { it.id == trackId }?.clientId ?: 0' in _apu449
             and 'try await api.call("tracks")' in swift_decl(_pgweb, 'struct WebsiteTrackScreen: View')
             and 'if (owner > 0) nav.navigate("track/$owner/$id") else trackNotHere = id' in _aps449
             and 'Confirm(PageRules.TRACK_TITLE, PageRules.TRACK_NOT_HERE, PageRules.TRACK_ON_WEBSITE,' in _aps449 and 'openSitePage(api, context, PageRules.trackPath(id))' in _aps449
             and 'Announce(if (trackAsked != 0) PageRules.TRACK_LOADING else null)' in _aps449
             and all(w in _apm449 and w in _swift449 for w in ('"Loading track…"', '"Open the track on the website"', '"track.php?id=',
                 '"That track is not among your active tracks, so it cannot be opened here. Open it on the website."')),
             '4.49.0 (pages), Android: a link marked family "admin" opens the administration screens, one marked native opens the app\'s own client or track screen (a track found among the active tracks as on the iPhone, else offered on the website in its words), any other a page')
static_check('load(api, to = PageTarget(form.family, to, AdminRules.filterQuery(form, action, entered.toMap()), part.takeIf { to == section && form.family == family }))' in _aps449
             and 'if (t.family == PageFamily.PAGE && !t.part.isNullOrEmpty()) body.put("part", t.part)' in _a449['AdminModel.kt'] and "$_GET['part']" in _apg449
             and "'The page is shown again.'" in _apg449
             and 'val said = r.str("message") ?: if (family == PageFamily.PAGE && r.has("message")) "" else "Done."' in _a449['AdminModel.kt']
             and 'notice = out.message.ifEmpty { null }' in _aps449
             and 'load(api, keepNotice = out.message.isNotEmpty(), anchor = next?.anchor, to = to)' in _aps449,
             '4.49.0 (pages), Android: a GET form is a read with its fields as the query, an empty message is not announced, and "next" is followed by its own family')
static_check(0 < _a449['Api.kt'].index('PageRules.isFile(conn.getHeaderField("Content-Disposition"), conn.contentType)') < _a449['Api.kt'].index('val text = stream?.bufferedReader(Charsets.UTF_8)')
             and 'into.receive(conn.getHeaderField("Content-Disposition"), conn.inputStream)' in _a449['Api.kt']
             and "$GLOBALS['HEADLESS_FILE'] = true;" in _apg449
             and 'if (expectFile && !store.phoneCanKeepClientData) throw ApiException(NO_LOCK_NO_FILE)' in _a449['Api.kt']
             and 'PageFileSink(java.io.File(docsFolder, PageRules.FOLDER)) { store.phoneCanKeepClientData }' in _a449['Api.kt']
             and _a449['Api.kt'].count('"This phone has no screen lock, so documents are not saved on it to open. Open it on the website, or set a screen lock in Settings."') == 1
             and 'const val NO_LOCK_NO_FILE = "This phone has no screen lock, so documents are not saved on it to open. Open it on the website, or set a screen lock in Settings."' in _a449['PageFiles.kt']
             and 'if (!canKeep()) {' in _a449['PageFiles.kt'] and 'part.delete()' in _a449['PageFiles.kt'] and 'into.discard()' in _a449['Api.kt']
             and 'java.io.File(docsFolder, PageRules.FOLDER).listFiles { f -> f.name.endsWith(".tmp") || docExpired(f.lastModified(), now) }?.forEach { it.delete() }' in _a449['Api.kt']
             and 'fun downloaded(name: String): String = "Downloaded $name."' in _apm449 and 'notice = PageRules.downloaded(f.name)' in _aps449
             and 'const val NOT_A_FILE = "The server did not send a file, so nothing was downloaded."' in _apm449
             and 'f != null -> PageRules.downloaded(f.name) to openDownloaded(context, f.file)' in _apu449 and 'else -> null to PageRules.notAFile(answer.reply)' in _apu449
             # A described page in place of the file (an administrator must confirm it is them first) opens as a page, handed what was read.
             and 'val instead = if (f == null && nav != null) PageRules.pageInsteadOfFile(answer.reply, page, query) else null' in _apu449
             and 'if (reply.optBoolean("ok") && reply.optJSONArray("blocks") != null) parseAdminPage(reply, asked, query, PageFamily.PAGE) else null' in _apm449
             and 'if (PageRules.fileReplacesPage(partsAsked, page)) page = null' in _aps449
             and 'suspend fun openDocument(api: Api, context: android.content.Context, id: Int): String? = openDownloaded(context, api.download(id, api.docsFolder))' in _a449['ui/DocumentsScreen.kt']
             and 'openDownloaded(context, file.file)' in _aps449,
             '4.49.0 (pages), Android: a file answer is told by its Content-Disposition header before anything is read as JSON, streamed to disk under a client document\'s rules, offered as one is, said once as "Downloaded NAME.", and never taken from a page that is not a file')
static_check('ActivityResultContracts.OpenDocument()' in _aps449 and 'GetContent' not in _aall449
             and 'picker.launch(PageRules.pickerTypes(f.accept).toTypedArray())' in _aps449
             and '"csv" to listOf("text/csv", "text/comma-separated-values", "application/csv", "application/vnd.ms-excel", "text/plain")' in _apm449
             and all('accept=".csv,text/csv"' in (root / 'public' / f).read_text() for f in ('equipment_import.php', 'client_import.php'))
             and "api_admin_files($input['files'] ?? null)" in _apg449
             and 'out.put(f.name, JSONObject().put("name", it.name).put("data", java.util.Base64.getEncoder().encodeToString(it.bytes)))' in _a449['AdminModel.kt'],
             '4.49.0 (pages), Android: a form with a file field opens the system document picker for the types the field accepts (a CSV for the import pages) and sends the file in "files" as base64')
static_check('const val MENU_TITLE = "Reports, billing and more"' in _apm449 and 'const val MENU_HINT = "Website pages in the app"' in _apm449
             and 'const val NONE = "No more pages are available to your account."' in _apm449 and 'const val SERVER = "4.49"' in _apm449
             and 'if (pagesOffered(api)) ListRow(listOf(org.casemanagement.app.PageRules.MENU_TITLE, org.casemanagement.app.PageRules.MENU_HINT), onClick = { nav.navigate("pages") })' in _a449['ui/MoreScreen.kt']
             and 'fun pagesOffered(api: Api): Boolean = serverAtLeast(api.serverVersion, PageRules.SERVER)' in _apu449
             and 'val state = rememberLoaded(api.userId) { parsePages(api.page("pages").reply) }' in _apu449
             and 'if (home.pages.isEmpty()) Text(PageRules.NONE)' in _apu449 and 'Heading(group.ifBlank { PageRules.OTHER_GROUP })' in _apu449 and 'const val OTHER_GROUP = "Other"' in _apm449
             and 'HeadedSection(group.title.isEmpty ? "Other" : group.title) {' in _pgweb
             and 'ListRow(listOfNotNull(p.title, p.summary.takeIf { it.isNotBlank() }), action = "open it", onClick = { nav.navigate(pageRoute(p.id)) })' in _apu449
             and 'if (org.casemanagement.app.AdminRules.entryShown(api.permsLoaded, api.perms)) ListRow(listOfNotNull("Administration", "Settings, users, offices, wording, connections and software update",' in _a449['ui/MoreScreen.kt'],
             '4.49.0 (pages), Android: More has "Reports, billing and more" (hint "Website pages in the app" in the same label) on a 4.49 server, listing the pages by group; Administration is unchanged')
_aentry449 = (
    ('ui/ClientsScreen.kt', 'PageDownloadButton(api, org.casemanagement.app.PageRules.CLIENT_ZIP, "client_export", mapOf("id" to id.toString()), nav)', 'const val CLIENT_ZIP = "Download the client\'s file (ZIP)"', 'client_export', 'clients', "$_GET['id']"),
    ('ui/ClientsScreen.kt', 'PageOpenButton(nav, org.casemanagement.app.PageRules.CLIENT_ADMIN_STEPS, "client", mapOf("id" to id.toString()), org.casemanagement.app.PageRules.CLIENT_RECORDS_PART)', 'const val CLIENT_ADMIN_STEPS = "Administrator steps for this record (legal hold, purge)"', 'client', 'clients', "$_GET['id']"),
    ('ui/V438Screens.kt', 'if (pages) PageOpenButton(nav, org.casemanagement.app.PageRules.INVOICES_PAGE, "invoices", if (single > 0) mapOf("id" to single.toString()) else emptyMap())', 'const val INVOICES_PAGE = "Payments, write-off, void and memo (Invoices page)"', 'invoices', 'billing', ''),
    ('ui/V438Screens.kt', 'PageDownloadButton(api, org.casemanagement.app.PageRules.INVOICE_DOWNLOAD, "invoice_pdf", mapOf("invoice" to id.toString()), nav)', 'const val INVOICE_DOWNLOAD = "Download the invoice"', 'invoice_pdf', 'billing', "$_GET['invoice']"),
    ('ui/TrackScreen.kt', 'if (pagesOffered(api) && api.can("reports")) PageOpenButton(nav, org.casemanagement.app.PageRules.TRACK_REPORT, "report", mapOf("track" to trackId.toString()))', 'const val TRACK_REPORT = "Training progress report"', 'report', 'reports', "$_GET['track']"),
    ('ui/V437Screens.kt', 'if (pagesOffered(api) && api.can("reports")) PageOpenButton(nav, org.casemanagement.app.PageRules.EVAL_REPORT, "eval_report", mapOf("assessment" to assessmentId.toString()))', 'const val EVAL_REPORT = "Download or email the evaluation report"', 'eval_report', 'reports', "$_GET['assessment']"),
    ('ui/EquipmentScreen.kt', 'PageOpenButton(nav, org.casemanagement.app.PageRules.EQUIPMENT_IMPORT, "equipment_import")', 'const val EQUIPMENT_IMPORT = "Import equipment"', 'equipment_import', 'equipment', ''),
    ('ui/EquipmentScreen.kt', 'PageOpenButton(nav, org.casemanagement.app.PageRules.EQUIPMENT_LABELS, "equipment_labels")', 'const val EQUIPMENT_LABELS = "QR labels"', 'equipment_labels', 'equipment', ''),
    ('ui/EquipmentScreen.kt', 'PageOpenButton(nav, org.casemanagement.app.PageRules.EQUIPMENT_PAGE, "equipment")', 'const val EQUIPMENT_PAGE = "Equipment page (loan from a scanned label, correct a last service date)"', 'equipment', 'equipment', ''),
)
_aentrybad449 = [e[3] + ': ' + w for e in _aentry449 for w, ok in (
    ('the button', e[1] in _a449[e[0]]), ('its words', e[2] in _apm449),
    ('the page and its permission', re.search(r"'%s' => \[[^\n]*, '%s', (true|false)\]," % (e[3], e[4]), _apg449) is not None),
    ('the query name', e[5] == '' or e[5] in (root / 'public' / (e[3] + '.php')).read_text())) if not ok]
static_check(_aentrybad449 == []
             and 'if (savedAt == null && pagesOffered(api) && api.can("clients")) {' in _a449['ui/ClientsScreen.kt']
             and 'Heading(org.casemanagement.app.PageRules.CLIENT_RECORDS_HEADING)' in _a449['ui/ClientsScreen.kt'] and 'const val CLIENT_RECORDS_HEADING = "Record keeping"' in _apm449
             and 'HeadedSection("Record keeping") {' in _swift449 and "$_GET['id']" in (root / 'public/invoices.php').read_text()
             and 'fun invoiceDownload(number: String): String = if (number.isBlank()) INVOICE_DOWNLOAD else "$INVOICE_DOWNLOAD $number"' in _apm449
             and 'spoken: "Download the invoice \\(inv.invoiceNumber)"' in _swift449
             and 'const val DOWNLOADING = "Please wait…"' in _apm449 and 'const val ANOTHER_OPENING = "Another page is still being opened. Wait for it."' in _apm449
             and '"Another page is still being opened. Wait for it."' in _swift449
             and 'page = if (t.family == PageFamily.PAGE) p.onlyPart(t.part) else p' in _aps449 and 'page = if (family == PageFamily.PAGE) shown.onlyPart(part) else shown' in _aps449 and 'if (org.casemanagement.app.AdminRules.entryShown(api.permsLoaded, api.perms))\n                    PageOpenButton(' in _a449['ui/ClientsScreen.kt']
             and 'val pages = pagesOffered(api) && api.can("billing")' in _a449['ui/V438Screens.kt'] and 'if (pagesOffered(api) && api.can("equipment")) {' in _a449['ui/EquipmentScreen.kt']
             and 'downloadPageFile(api, context, "invoice_pdf", mapOf("invoice" to invoice.toString()), nav)' in _a449['ui/V438Screens.kt']
             # 4.49.0: a GET form's ticked boxes go in the query as one text, each item followed by U+001F (one box alone too).
             and 'if (chosen.isEmpty()) q.remove(f.name) else q[f.name] = chosen.joinToString("") { it + LIST_SEPARATOR }' in _a449['AdminModel.kt'] and 'const val LIST_SEPARATOR = "\\u001F"' in _a449['AdminModel.kt']
             and 'const val CLIENT_RECORDS_PART = "records-h"' in _apm449 and '<h2 id="records-h">' in (root / 'public/client.php').read_text(),
             '4.49.0 (pages), Android: the app\'s own screens offer their pages in the contract\'s words, each with the page\'s own permission and the website\'s query names (%s)' % _aentrybad449)
# 4.49.1: the label scanner on Android, as the iPhone's (the checks above): the same words, the same rule, the same place.
_agradle449 = (root / 'android/app/build.gradle.kts').read_text().lower()
_amanifest4491 = (root / 'android/app/src/main/AndroidManifest.xml').read_text()
_ascan4491 = _a449['ui/LabelScanScreen.kt']
_ascanrules4491 = _a449['LabelScan.kt']
_iosscan4491 = (root / 'ios/Sources/AdminModel.swift').read_text()
_ascanwords4491 = [('SCAN_BUTTON', 'scanButton', 'Scan an equipment label'), ('SCAN_TITLE', 'scanTitle', 'Scan an equipment label'),
                   ('SCAN_HELP', 'scanHelp', "Point the camera at the QR code on the item's label. The item opens as soon as the label is read."),
                   ('SCAN_READ', 'scanRead', 'Label read: opening the item.'),
                   ('SCAN_NOT_A_LABEL', 'scanNotALabel', "That code is not one of this system's equipment labels. Point the camera at the QR code printed on the item's label."),
                   ('SCAN_NOT_SUPPORTED', 'scanNotSupported', 'This device cannot read a label with its camera. Open the Equipment page and choose the item there.'),
                   ('EQUIPMENT_PAGE_INSTEAD', 'equipmentPageInstead', 'Open the Equipment page instead')]
static_check(all('const val %s = "%s"' % (k, w) in _apm449 and 'static let %s = "%s"' % (i, w) in _iosscan4491 for k, i, w in _ascanwords4491)
             # The one sentence that differs says "the phone's Settings", as the Android app says it everywhere.
             and 'const val SCAN_NO_CAMERA = "The app may not use the camera, so it cannot read a label. Allow the camera for this app in the phone\'s Settings, or open the Equipment page and choose the item there."' in _apm449
             and 'static let scanNoCamera = "The app may not use the camera, so it cannot read a label. Allow the camera for this app in Settings, or open the Equipment page and choose the item there."' in _iosscan4491
             and 'const val SCAN_CAMERA = "Camera, looking for a label"' in _apm449 and '.accessibilityLabel("Camera, looking for a label")' in _pgscanner,
             '4.49.1 scanner, Android: the scanner\'s words are the iPhone\'s, letter for letter, but for "the phone\'s Settings"')
static_check('if (pagesOffered(api) && api.can("equipment")) {\n                ScanLabelButton(nav)\n                PageOpenButton(nav, org.casemanagement.app.PageRules.EQUIPMENT_IMPORT, "equipment_import")' in _a449['ui/EquipmentScreen.kt']
             and 'composable(org.casemanagement.app.LabelScan.ROUTE) { LabelScanScreen(nav) }' in _a449['ui/RootScreen.kt']
             and 'org.casemanagement.app.LabelScan.ROUTE to org.casemanagement.app.PageRules.SCAN_TITLE' in _a449['ui/RootScreen.kt']
             # The camera is asked for only when the button is pressed; a refusal is said once and stays under the button, with the Equipment page.
             and _ascan4491.count('permission.launch(Manifest.permission.CAMERA)') == 1 and 'take(LabelScan.pressed(hasCamera, cameraAllowed(context))) {' in _ascan4491
             and 'take(LabelScan.answered(granted)) { }' in _ascan4491 and 'is ScanStep.Refuse -> { problem = step.why; announce(view, step.why) }' in _ascan4491
             and 'Text(why, modifier = Modifier.oneStopWith(why))\n        PageOpenButton(nav, PageRules.EQUIPMENT_PAGE_INSTEAD, "equipment")' in _ascan4491
             and 'if (!hasCamera) ScanStep.Refuse(PageRules.SCAN_NOT_SUPPORTED) else if (allowed) ScanStep.Open else ScanStep.Ask' in _ascanrules4491
             and 'fun answered(granted: Boolean): ScanStep = if (granted) ScanStep.Open else ScanStep.Refuse(PageRules.SCAN_NO_CAMERA)' in _ascanrules4491,
             '4.49.1 scanner, Android: "Scan an equipment label" is first of the equipment pages on the Equipment screen, under the same conditions as the iPhone; the camera is asked for only when it is pressed, and a refusal is said once in words with the Equipment page offered')
static_check('PageRules.scanId(code)?.let { done = true; return LabelRead.Item(it) }' in _ascanrules4491 and 'if (code == lastRefused) return LabelRead.Nothing' in _ascanrules4491
             and 'if (done) return LabelRead.Nothing' in _ascanrules4491
             and _ascan4491.count('announce(view, PageRules.SCAN_READ)') == 1 and 'leaveFor(pageRoute("equipment", mapOf("scan" to read.id.toString())))' in _ascan4491
             and 'fun leaveFor(route: String) = nav.navigate(route) { popUpTo(LabelScan.ROUTE) { inclusive = true } }' in _ascan4491
             and 'LabelRead.NotALabel -> { refused = PageRules.SCAN_NOT_A_LABEL; announce(view, PageRules.SCAN_NOT_A_LABEL) }' in _ascan4491
             # The rule is the iPhone's: http or https, a path that ends /equipment.php, one scan value of 1 to 9 digits above zero.
             and 'if (scheme != "https" && scheme != "http") return null' in _apm449 and 'if (percentDecoded(path)?.endsWith("/equipment.php") != true) return null' in _apm449
             and 'val value = values.singleOrNull() ?: return null' in _apm449 and "if (value.isEmpty() || value.length > 9 || !value.all { it in '0'..'9' }) return null" in _apm449
             and 'return value.toInt().takeIf { it > 0 }' in _apm449,
             '4.49.1 scanner, Android: only the item number of an equipment label is taken from a code (the iPhone\'s rule); a label is said once, the scanner leaves and the item opens as the website shows a scanned item; any other code is said once, not once a picture')
static_check('if (!locked && !opening) LabelCamera(' in _ascan4491 and 'cameras.bindToLifecycle(owner, which, shown, looked)' in _ascan4491
             and 'try { provider?.unbind(*bound) } catch (e: Exception) { }' in _ascan4491 and 'finally { image.close() }' in _ascan4491
             and '.semantics { contentDescription = PageRules.SCAN_CAMERA }' in _ascan4491 and 'importantForAccessibility = View.IMPORTANT_FOR_ACCESSIBILITY_NO_HIDE_DESCENDANTS' in _ascan4491
             and 'QRCodeReader().decode(' in _ascanrules4491 and 'MultiFormatReader' not in _aall449
             and not any(w in _ascan4491 + _ascanrules4491 for w in ('Log.', 'println(', 'api.call', 'api.page', 'Intent(', 'Uri.parse', 'openUri', 'SharedPreferences', 'DraftStore', 'SecureStore', 'ImageCapture', 'VideoCapture', 'toBitmap')),
             '4.49.1 scanner, Android: the camera runs only while the scanner is in front and the app is unlocked, its picture is one plain stop for a screen reader, only QR codes are read (on the phone), and nothing of a picture or a code is kept, logged, sent or opened')
static_check(all(re.search(r'implementation\("%s:[0-9.]+"\)' % re.escape(lib), _agradle449) for lib in ('androidx.camera:camera-camera2', 'androidx.camera:camera-lifecycle', 'androidx.camera:camera-view', 'com.google.zxing:core'))
             and not any(w in _agradle449 for w in ('mlkit', 'play-services', 'com.google.android.gms', 'zxing-android-embedded', 'com.journeyapps'))
             and '<uses-permission android:name="android.permission.CAMERA" />' in _amanifest4491
             and all('<uses-feature android:name="%s" android:required="false" />' % f in _amanifest4491 for f in ('android.hardware.camera.any', 'android.hardware.camera', 'android.hardware.camera.autofocus'))
             # "Take a photo" opens the phone's camera app, which Android allows an app that names the camera permission only once it has it.
             and 'if (cameraAllowed(context)) open()' in _a449['ui/PhotoPick.kt'] and 'if (granted) open() else onError(CAMERA_NOT_ALLOWED)' in _a449['ui/PhotoPick.kt'],
             '4.49.1 scanner, Android: the camera is CameraX and the code reader ZXing\'s core (open libraries; no ML Kit, no Google Play services), no device is left out of the store for the camera, and "Take a photo" asks for the camera too')
# 4.49.1: the server's warning with the five older AI drafts, on Android as on the iPhone (the checks above).
_acw4491 = _a449['Casework449.kt']
_anote4491 = _a449['ui/ClientsScreen.kt']
_areport4491 = _a449['ui/TrackScreen.kt']
static_check('const val WARNING_START = "The draft still uses "' in _acw4491 and 'static let warningStart = "The draft still uses "' in _swift449
             and 'fun formatWarning(message: String?, r: JSONObject?): String? {\n        warning(r)?.let { return it }' in _acw4491
             and 'return if (sentence.contains(w)) sentence else "$sentence $w"' in _acw4491
             and 'cleanupWarning?.let { Text(it) }\n            Field("Note", body,' in _anote4491
             and 'cleanupWarning = org.casemanagement.app.Casework.warning(r)\n                                notice = org.casemanagement.app.Casework.withWarning("Note cleaned up. Review it before saving. Restore my original text puts back what you wrote.", r)' in _anote4491
             and 'SecondaryButton("Restore my original text") { body = o; original = null; cleanupWarning = null; notice = "Your original text is back." }' in _anote4491
             and 'formatWarning?.let { Text(it) }\n            sectionsBefore?.let { old -> SecondaryButton("Restore my sections") { sections = old; sectionsBefore = null; formatWarning = null;' in _anote4491
             and 'formatWarning = org.casemanagement.app.Casework.formatWarning(sentence, r)\n                        notice = org.casemanagement.app.Casework.said(sentence, r)' in _anote4491
             and _anote4491.count('formatWarning = null') == 3 and _anote4491.count('cleanupWarning = null') == 2,
             '4.49.1 warning, Android: Clean up with AI shows the server\'s warning above the Note box and Format with AI at the top of the sections (taken from the end of the server\'s sentence, which has no warning field), each said once with the result and gone when the person\'s own text is put back')
static_check('Announce(org.casemanagement.app.Casework.withWarning("Result ready. The AI never saves on its own.", r), key = resultText)' in _a449['ui/AiScreens.kt']
             and re.search(r'ErrorText\("This summary is incomplete[^\n]*\n\s*org\.casemanagement\.app\.Casework\.warning\(r\)\?\.let \{ Text\(it\) \}\n\s*Field\("Summary", draft,', _a449['ui/AiScreens.kt'])
             and 'introWarning?.let { Text(it) }\n        Field("Personal message", intro,' in _areport4491 and 'sectionsWarning?.let { Text(it) }\n        Field("Barriers", barriers,' in _areport4491
             and 'introWarning = org.casemanagement.app.Casework.warning(r)' in _areport4491 and re.search(r'r\.str\("placeholder_warning"\),\s*introWarning\)\.joinToString\(" "\)', _areport4491)
             and 'sectionsWarning = org.casemanagement.app.Casework.warning(r)\n                notice = org.casemanagement.app.Casework.withWarning("Barriers and recommendations drafted below what you wrote. Review them before sending."' in _areport4491
             and 'notice = listOfNotNull(justificationNotice(r), placeholderNote(why), org.casemanagement.app.Casework.warning(r)).joinToString(" ")' in _a449['ui/ProcurementScreens.kt'],
             '4.49.1 warning, Android: the case summary shows the warning above its box after the incomplete line, the report above Personal message and above Barriers, and the device justification inside its one notice; each is said once with the result')
static_check('var built by remember(t) { mutableIntStateOf(PageRules.TABLE_ROWS) }' in _aps449 and 't.rows.take(built).forEachIndexed { i, row ->' in _aps449
             and 'if (t.rows.size > built) SecondaryButton(PageRules.moreRows(t.rows.size - built)) { moveTo = built; built += PageRules.TABLE_ROWS }' in _aps449
             and 'const val TABLE_ROWS = 100' in _apm449,
             '4.49.0 (pages), Android: a long table\'s rows are built a hundred at a time, each row one stop')
static_check('MicRules.OWN_SENTENCES' in between(_a449['Recording.kt'], 'val OWN_PHRASES = listOf(', '/** A number the app says')
             and 'val OWN_SENTENCES: List<String> = OWN_NAMES.flatMap { listOf(changedMessage(it), microphoneLine(it)) }' in _a449['Recording.kt']
             and 'listOf(ownPatternAround(MicRules.INSTEAD_BEFORE, MicRules.INSTEAD_AFTER))' in _a449['Recording.kt'] and 'MicRules.noteSaid(name)' in _a449['RecordingService.kt']
             and '"check_in"' in between(_a449['ui/V435Helpers.kt'], 'val QUEUED_OUTCOME_HIDES = setOf(', ')'),
             '4.49.0 (parity), Android: the app\'s own microphone sentences are kept out of a transcript, and Check in stays hidden for a session with a kept completion')
# 4.49.0, Android: the daily casework on the server's new actions (inc/api_449.php), as the app's own screens.
_acw449, _acs449 = _a449['Casework449.kt'], _a449['ui/V449Screens.kt']
_icw449 = (root / 'ios/Sources/CaseworkRules.swift').read_text()
_pcw449 = (root / 'public/inc/api_449.php').read_text()
_akw449 = dict(re.findall(r'const val (\w+) = "((?:[^"\\]|\\.)*)"', _acw449))
_ikw449 = dict(re.findall(r'static let (\w+) = "((?:[^"\\]|\\.)*)"', _icw449))
_asame449 = {'CLOSED': 'closedTitle', 'FILTERS': 'filters', 'ALL_CLIENTS': 'allClients', 'ALL_OFFICES': 'allOffices', 'ALL_STATUSES': 'allStatuses', 'MINE': 'taughtByMe',
             'APPLY': 'applyFilters', 'CLEAR': 'clearFilters', 'NO_CLOSED': 'noClosed', 'WRITE_NOW': 'writeNow', 'OPEN_TRACK': 'openTrack', 'CLOSE_TITLE': 'bulkTitle',
             'CLOSE_NONE': 'bulkNone', 'CLOSE_BUTTON': 'bulkButton', 'CLOSE_CONFIRM': 'bulkConfirm', 'PRACTICE_ALL': 'practiceRow', 'PRACTICE': 'practiceTitle', 'PRACTICE_EMPTY': 'practiceEmpty',
             'FEEDBACK_LABEL': 'feedbackLabel', 'NO_FEEDBACK': 'noFeedback', 'SAVE_FEEDBACK': 'saveFeedback', 'UPDATE_FEEDBACK': 'updateFeedback', 'FEEDBACK_NEEDED': 'feedbackEmpty',
             'DRAFTING_HOMEWORK': 'draftingHomework', 'AI_DRAFT': 'aiDraftHeading', 'REVIEW_TITLE': 'ackTitle', 'REVIEW_BOX': 'ackLabel', 'REVIEW_NEEDED': 'ackEmpty',
             'ADD_REFERRAL': 'addReferral', 'ADD_REFERRAL_BUTTON': 'referralSave', 'REFERRAL_NAME_NEEDED': 'referralNoName', 'INVOICE': 'invoiceHeading',
             'GENERATE_INVOICE': 'invoiceGenerate', 'INVOICE_READING': 'invoiceLoading', 'INVOICE_RETRY': 'invoiceRetryName', 'CLOSE_SEVERAL': 'closeSeveral',
             'OPEN_REQUESTS': 'openRequests', 'SET_THEM_TO': 'setThemTo', 'CLOSE_REQUESTS_BUTTON': 'closeChosen', 'CLOSE_REQUESTS_NONE': 'closeNone',
             'NOUN_CLOSED': 'closedNoun', 'NOUN_PRACTICE': 'practiceNoun', 'NOUN_NOTES': 'notesNoun', 'TRACK_NOTES': 'trackNotesHeading', 'NO_VERSIONS': 'versionsEmpty',
             'AI_QUALITY': 'qualityTitle', 'AI_QUALITY_HINT': 'qualityHint', 'LAST_30': 'qualityLast30', 'STAFF_FEEDBACK': 'qualityStaff', 'NO_STAFF_FEEDBACK': 'qualityNoStaff',
             'NO_AI_REQUESTS': 'qualityEmpty', 'NOT_RATED': 'notRated', 'CHOOSE_RATING': 'chooseRating', 'RATING_LABEL': 'ratingLabel', 'COMMENT_LABEL': 'commentLabel',
             'RATING_NEEDED': 'ratingMissing', 'SIGNATURE': 'signatureTitle', 'SIGNATURE_UNREADABLE': 'signatureUnreadable'}
_awbad449 = sorted(k for k, i in _asame449.items() if k not in _akw449 or _akw449[k] != _ikw449.get(i))
static_check(not _awbad449
             # A label's "(required)" or "(optional)" is added by the phone's own field, so the whole label reads as the iPhone's.
             and _akw449.get('REFERRAL_NAME', '') + ' (required)' == _ikw449.get('referralName') and _akw449.get('REFERRAL_REASON', '') + ' (optional)' == _ikw449.get('referralReason')
             and _akw449.get('SESSION_SUBJECT', '') + ' (optional)' == _ikw449.get('noteSubject')
             and 'Field(CaseworkWords.REFERRAL_NAME, name, { name = it.take(Casework.REFERRAL_NAME_MAX) }, required = true, error = nameError)' in _acs449
             and 'Field(CaseworkWords.REFERRAL_REASON, reason, { reason = it.take(Casework.REFERRAL_REASON_MAX) }, hint = "optional", error = reasonError)' in _acs449
             # A button's name is the iPhone's, with what it is about after it.
             and 'fun draftHomework(subject: String): String = "%s: $subject"' % _ikw449.get('draftHomework') in _acw449
             and 'fun recordWhy(client: String, subject: String): String = "%s: $client, $subject"' % _ikw449.get('ackButton') in _acw449
             and 'fun publishCopy(client: String, type: String): String = "%s for $client, $type request"' % _ikw449.get('publishCopy') in _acw449
             and 'fun viewSignature(entry: String): String = "%s: $entry"' % _ikw449.get('viewSignature') in _acw449
             and 'fun showMore(noun: String): String = "Show more $noun"' in _acw449 and 'static func showMore(_ noun: String) -> String { "Show more \\(noun)" }' in _icw449
             and 'fun added(n: Int): String = if (n <= 0) "No more to show." else "$n more shown."' in _acw449
             and 'static func added(_ count: Int) -> String { count > 0 ? "\\(count) more shown." : "No more to show." }' in _icw449
             and 'fun closedCount(n: Int): String = if (n == 1) "1 closed session." else "$n closed sessions."' in _acw449
             and 'static func closedCount(_ n: Int) -> String { n == 1 ? "1 closed session." : "\\(n) closed sessions." }' in _icw449
             and 'fun versionsLabel(n: Int): String = "Earlier versions ($n)"' in _acw449 and 'static func earlierVersions(_ n: Int) -> String { "Earlier versions (\\(n))" }' in _icw449
             and 'fun aiRequests(n: Int): String = "AI requests ($n)"' in _acw449 and 'static func qualityHeading(_ n: Int) -> String { "AI requests (\\(n))" }' in _icw449
             and 'fun aiRequestTitle(id: Int): String = "AI request #$id"' in _acw449 and 'static func ratingTitle(_ id: Int) -> String { "AI request #\\(id)" }' in _icw449
             and '"Present: nobody."' in _acw449 and '"Present: nobody."' in _icw449 and '"Absent: ${names.joinToString(", ")}."' in _acw449
             # What each box takes is what the server takes.
             and 'const val RATIONALE_MAX = 1000' in _acw449 and 'static let ackMax = 1000' in _icw449 and 'const val REFERRAL_NAME_MAX = 120' in _acw449 and 'static let referralNameMax = 120' in _icw449
             and 'const val REFERRAL_REASON_MAX = 255' in _acw449 and 'static let referralReasonMax = 255' in _icw449 and 'const val SUBJECT_MAX = 255' in _acw449 and 'static let noteSubjectMax = 255' in _icw449,
             '4.49.0 (casework), Android: the screens\' own words are the iPhone\'s, word for word (%s)' % _awbad449)
_aacts449 = ['closed_sessions', 'close_sessions_choices', 'close_sessions', 'homework_practice', 'homework_feedback', 'ai_homework_draft', 'doc_review_ack', 'add_referral',
             'invoice_preview', 'generate_invoice', 'portal_request_publish', 'portal_requests_close', 'note_versions', 'ai_quality', 'ai_quality_rate', 'work_log_signature']
_aposts449 = set(re.findall(r'"(\w+)"', between(_acw449, 'val POSTS = setOf(', ')')))
static_check(all('"%s"' % a in _aall449 and "case '%s': {" % a in _pcw449 for a in _aacts449)
             and _aposts449 == {'close_sessions', 'homework_feedback', 'ai_homework_draft', 'doc_review_ack', 'add_referral', 'generate_invoice', 'portal_request_publish',
                                'portal_requests_close', 'ai_quality_rate'}
             # None of the changes is kept to send later, and none of the reads is kept as an offline copy.
             and not any(re.search(r'saveOrQueue\(api, "%s"' % a, _aall449) for a in _aacts449)
             and not any('"%s"' % a in _a449['OfflineEntries.kt'] + _a449['CachePolicy.kt'] for a in _aacts449)
             and not any(w in _acs449 for w in ('cachedCall', 'saveOrQueue', 'java.io.File', 'openFileOutput', 'FileOutputStream', 'cacheDir', 'filesDir', 'api.store', 'SharedPreferences', 'Log.', 'println('))
             # The two that create something are sent once, with one key for the life of the form.
             and 'api.callOnce("add_referral", Casework.referralBody(name, reason), idem, { idem = it }, "the referral")' in _acs449
             and 'api.callOnce("generate_invoice", JSONObject().put("track_id", trackId), idem, { idem = it }, "the invoice")' in _acs449
             and 'fun caseworkOffered(api: Api): Boolean = serverAtLeast(api.serverVersion, Casework.SERVER)' in _acs449 and 'const val SERVER = "4.49"' in _acw449,
             '4.49.0 (casework), Android: each new action is called by the name the server has, none is queued or kept offline, a referral and an invoice are sent once with a key, and all of it is offered on a 4.49 server only')
_aclose449 = between(_acs449, 'fun CloseSeveralDialog', 'fun PracticeScreen')
_asched449 = _a449['ui/ScheduleScreen.kt']
static_check('val casework = caseworkOffered(api) && api.can("schedule")' in _asched449
             and _asched449.index('Tick("My sessions only"') < _asched449.index('nav.navigate("closedSessions")') < _asched449.index('closeChoices.data?.takeIf { it.offered && savedAt == null }')
             and 'composable("closedSessions") { ClosedSessionsScreen(api, nav) }' in _a449['ui/RootScreen.kt']
             and 'if (d != null && d.offices.isNotEmpty()) Choice("Office"' in _acs449 and 'if (d?.filtered == true) SecondaryButton(CaseworkWords.CLEAR)' in _acs449
             and 'said = if (r.sessions.isEmpty()) r.emptyText.ifEmpty { CaseworkWords.NO_CLOSED } else CaseworkWords.closedCount(r.page.total)' in _acs449
             and 'if (s.canWriteNote && clientsOk) SecondaryButton(CaseworkWords.writeNow(s.client, start))' in _acs449
             and 'if (s.workLogId != null && track != null && clientsOk) SecondaryButton(CaseworkWords.openTrack(s.client, s.trackTitle ?: ""))' in _acs449
             and 'fun openClient(client: String): String = "Open the client record for $client"' in _acw449
             # Several at once: the server's title, labels, button and question; nothing is sent before the question is answered.
             and 'FormDialog(choices.title.ifEmpty { CaseworkWords.CLOSE_TITLE }, button, busy' in _aclose449 and 'Tick(c.label, c.id in chosen' in _aclose449
             and 'Choice(choices.toLabel.ifEmpty { CaseworkWords.CLOSE_TO }, to, choices.toChoices' in _aclose449
             and 'mutableStateOf(first.toDefault.ifEmpty {' in _aclose449 and _aclose449.count('"close_sessions"') == 1
             and _aclose449.index('if (asking) Confirm(choices.confirm.ifEmpty') < _aclose449.index('"close_sessions"')
             and 'onDone(Casework.closeResult(api.call("close_sessions", body = Casework.closeBody(chosen, to))).said)' in _aclose449
             and 'throw ApiException(none.said, e.status, reply = e.reply)' in _aclose449
             and 'val said: String get() = (listOf(message) + skippedLines).filter { it.isNotBlank() }.joinToString(" ")' in _acw449,
             '4.49.0 (casework 1, 16), Android: Closed sessions is under "My sessions only" with the website\'s filters, and several ended sessions are recorded in the server\'s words, asked about first, with each skipped session read out')
_atrack449, _adocs449 = _a449['ui/TrackScreen.kt'], _a449['ui/DocumentsScreen.kt']
static_check('val practice = nav != null && caseworkOffered(api) && api.can("clients")' in _adocs449 and 'nav?.navigate("practice/$clientId/${h.id}")' in _adocs449
             and 'nav?.navigate("practice/$clientId/0")' in _adocs449 and 'Field(label, text, { text = it.take(p.feedbackMax) }, singleLine = false, minLines = 3, required = true, error = boxError)' in _acs449
             and 'api.call("homework_feedback", body = Casework.feedbackBody(u.id, text))' in _acs449
             # A homework draft fills the one Assign homework form; the only thing that saves is that form's Assign.
             and 'val canDraftHomework = paged && api.can("clients") && api.aiHas("homework_draft") && t.active' in _atrack449
             and 'AssignHomeworkDialog(api, clientId, onDone = { m -> homeworkDraft = null; notice = m }, onCancel = { homeworkDraft = null }, draft = d, draftTrack = trackId)' in _atrack449
             and _adocs449.count('"assign_homework"') == 1 and '"assign_homework"' not in _acs449 + _atrack449
             and 'Announce(draft?.said?.ifBlank { null }, key = draft)' in _adocs449 and 'Heading(org.casemanagement.app.CaseworkWords.AI_DRAFT)' in _adocs449,
             '4.49.0 (casework 2, 3), Android: practice updates and feedback open from the client\'s homework, and a homework draft from a note only fills the Assign homework form, with its message and warning said once')
_atools449 = _a449['ui/MoreTools.kt']
_areview449 = between(_acs449, 'fun ReviewAckDialog', 'ErrorText(error, focusKey = presses)')
static_check('CaseworkWords.recordWhy(i.optString("client_name"), i.str("subject") ?: "Case note")' in _atools449
             and 'api.call("doc_review_ack", body = Casework.reviewAckBody(noteId, item.optString("fingerprint"), text))' in _areview449
             and 'if (Casework.reviewStale(e))' in _areview449 and 'list()?.let { onStale(message, it) }' in _areview449
             and 'if (fresh.none { it.optInt("note_id") == reviewFor }) { reviewFor = 0; notice = null; error = message; errorKey++ }' in _atools449
             and 'fun reviewStale(e: ApiException): Boolean = e.status == 409 && e.reply?.optBoolean("stale") == true' in _acw449
             and 'Field(CaseworkWords.REVIEW_BOX, text, { text = it.take(Casework.RATIONALE_MAX) }, singleLine = false, minLines = 3, required = true, error = boxError)' in _areview449
             # Client requests: a copy published from a row with no question first, and several closed at once.
             and 'if (casework && q.optBoolean("can_publish")) SecondaryButton(' in _atools449 and 'api.call("portal_request_publish", body = JSONObject().put("id", q.optInt("id")))' in _atools449
             and 'if (casework && org.casemanagement.app.Casework.bulkClosable(list).size > 1)' in _atools449
             and 'var to by rememberSaveable { mutableStateOf("Done") }' in between(_acs449, 'fun CloseRequestsDialog', 'ErrorText(error, focusKey = presses)')
             and 'if (e.status == 409) { chosenText = ""; reload() }' in _acs449,
             '4.49.0 (casework 4, 7), Android: a flagged note is recorded as reviewed with why (a note edited meanwhile keeps what was typed), a records copy is published from its row, and several open requests are closed at once')
static_check('offsetKey = "notes_offset"' in _atrack449 and 'if (paged && n.versions > 0) SecondaryButton(org.casemanagement.app.CaseworkWords.versionsButton(n.versions, n.subject))' in _atrack449
             and 'if (onVersions != null) SecondaryButton(org.casemanagement.app.CaseworkWords.versionsButton(n.versions, n.subject), onClick = onVersions)' in _a449['ui/ClientsScreen.kt']
             and 'composable("noteVersions/{id}") { NoteVersionsScreen(api, n0(it, "id")) }' in _a449['ui/RootScreen.kt']
             and 'versions = n.optInt("versions").coerceAtLeast(0)' in _a449['Parsing.kt']
             # Each list that was cut has its "Show more", and the sentence that sent people to the website stays only for an older server.
             and all('ShowMore(%s, org.casemanagement.app.CaseworkWords.%s)' % (rows, noun) in _a449[f] for rows, noun, f in (
                 ('noteRows', 'NOUN_NOTES', 'ui/TrackScreen.kt'), ('logRows', 'NOUN_HOURS', 'ui/TrackScreen.kt'), ('more', 'NOUN_HISTORY', 'ui/TrackScreen.kt'),
                 ('more', 'NOUN_SERVICE', 'ui/EquipmentScreen.kt'), ('sessionRows', 'NOUN_SESSIONS', 'ui/ProgramsScreens.kt'), ('more', 'NOUN_REFERRALS', 'ui/TasksScreen.kt'),
                 ('more', 'NOUN_INCIDENTS', 'ui/ReportsScreens.kt'), ('more', 'NOUN_DEVICE_REQUESTS', 'ui/ProcurementScreens.kt')))
             and 'ShowMore(more, CaseworkWords.NOUN_CLOSED)' in _acs449 and 'ShowMore(more, CaseworkWords.NOUN_PRACTICE)' in _acs449
             and '!paged && t.logsTotal > logs.size -> Text("The older entries are on the website\'s track page.")' in _atrack449
             and 'else if (notes != null && notes.total > notes.notes.size) Text("The older notes are on the website\'s track page.")' in _atrack449
             and 'if (!paged && total > list.size) Text("Showing the latest' in _atrack449
             and 'if (!paged && d.maintenanceTotal > d.maintenance.size) Text("The older entries are on the website\'s equipment page.")' in _a449['ui/EquipmentScreen.kt']
             and 'if (!paged && sessionsTotal > sessions.size) Text(' in _a449['ui/ProgramsScreens.kt']
             and 'if (!casework) referralsCutText(list.size, total)?.let { Text(it) }' in _a449['ui/TasksScreen.kt']
             and 'fun pagedOn(api: Api, info: PageInfo): PageInfo = if (caseworkOffered(api)) info else info.copy(more = false)' in _acs449
             # What came is said once, focus goes to the first new row, and a row is never listed twice.
             and 'said = CaseworkWords.added(fresh.size)' in _acs449 and 'val fresh = Paging.fresh(rows, page, id)' in _acs449 and 'firstNew = if (fresh.isEmpty()) -1 else rows.size' in _acs449
             and 'try { bring.bringIntoView(); focus.requestFocus(); ScreenFocus.claim() }' in _acs449 and 'Announce(m.said, key = m.adds)' in _acs449
             and 'more = info.more && fresh.isNotEmpty()' in _acs449 and '"limit"' not in between(_acs449, 'fun <T> ShowMore', 'const val BUSY_WAIT'),
             '4.49.0 (casework 8, 9, 10), Android: track notes, hours, goal history, service history, cohort sessions, referrals, incidents and device requests have "Show more" (focus to the first new row, how many were added said once, no row twice), and an edited note offers its earlier versions')
_aclients449 = _a449['ui/ClientsScreen.kt']
_asig449 = between(_acs449, 'fun SignatureDialog', 'fun AddReferralDialog')
static_check('+ org.casemanagement.app.Casework.attendanceLines(s)' in _a449['ui/ProgramsScreens.kt']
             and 'Field(org.casemanagement.app.CaseworkWords.SESSION_SUBJECT, sessionSubject, { sessionSubject = it.take(org.casemanagement.app.Casework.SUBJECT_MAX) }, hint = "optional", error = fieldErrors["session_subject"])' in _aclients449
             and _aclients449.index('CaseworkWords.SESSION_SUBJECT') < _aclients449.index('Field("Session note", sessionNote')
             and 'org.casemanagement.app.Casework.sessionSubject(sessionNote, sessionSubject)?.let { payload.put("session_subject", it) }' in _aclients449
             and 'subject.trim().take(SUBJECT_MAX).takeIf { it.isNotEmpty() && note.isNotBlank() }' in _acw449
             # AI quality: the last row of the AI tools screen; administrators also see the summary and the staff feedback.
             and 'ListRow(listOf(org.casemanagement.app.CaseworkWords.AI_QUALITY, org.casemanagement.app.CaseworkWords.AI_QUALITY_HINT), action = "open it", onClick = { nav.navigate("aiQuality") })' in _a449['ui/AiScreens.kt']
             and 'if (q.isAdmin) {' in _acs449 and 'listOf("" to CaseworkWords.CHOOSE_RATING) + q.ratings.map { it to it }' in _acs449
             and 'api.call("ai_quality_rate", body = Casework.rateBody(r.id, rating, comment))' in _acs449
             # A signature: the server's sentence above the picture, its description as the picture's name, held in memory only.
             and 'if (paged && l.hasSignature && api.can("clients")) SecondaryButton(org.casemanagement.app.CaseworkWords.viewSignature(workLogSummary(l)))' in _atrack449
             and 'BitmapFactory.decodeByteArray(s.image, 0, s.image.size)' in _asig449 and 'contentDescription = s.alt.ifBlank { s.text }' in _asig449
             and _asig449.index('if (s.text.isNotBlank()) Text(s.text)') < _asig449.index('Image(picture.asImageBitmap()')
             and 'LaunchedEffect(locked) { if (locked) onClose() }' in _asig449 and 'rememberSaveable' not in _asig449,
             '4.49.0 (casework 11, 12, 13, 14), Android: a Pre-ETS session row says who was present and absent, Log hours has the session note\'s subject, AI quality lists the requests to rate, and a signed work entry shows its signature from memory only')
static_check('Announce(listOfNotNull("Result ready.", warning).joinToString(" "), key = text)' in _a449['ui/AiScreens.kt']
             and _a449['ui/AiScreens.kt'].count('warning = org.casemanagement.app.Casework.warning(r))') == 6
             and 'Announce(org.casemanagement.app.Casework.withWarning("Result ready.", r), key = resultText)' in _a449['ui/AiScreens.kt']
             and 'Announce(org.casemanagement.app.Casework.withWarning("Goal suggestions ready.", d), key = replyText)' in _a449['ui/V437Screens.kt']
             and 'warning = org.casemanagement.app.Casework.warning(r)' in _a449['ui/ActionCenter.kt']
             and 'announce(view, org.casemanagement.app.Casework.withWarning(if (draftIncomplete) AT_DRAFT_READY_INCOMPLETE else AT_DRAFT_READY, res))' in _a449['ui/AtServicesScreen.kt']
             and 'announce(view, org.casemanagement.app.Casework.withWarning(if (incomplete) AT_DRAFT_READY_INCOMPLETE else AT_DRAFT_READY, res))' in _adocs449
             and 'fun warning(r: JSONObject?): String? = r?.str("warning")?.trim()?.ifEmpty { null }' in _acw449
             # Suggested hours with a note: both are kept, the note is shown under the hours and said with them.
             and 'hoursRows = listOf(row); hoursNote = r.str("hours_note")' in _aclients449
             and 'if (!hoursNote.isNullOrBlank()) Text(hoursNote)' in between(_a449['ui/SessionUpdatesUi.kt'], 'if (hours != null) {', '} else if (!hoursNote.isNullOrBlank())')
             and 'else if (!hoursNote.isNullOrBlank()) s += " " + hoursNote.trim()' not in _a449['SessionUpdates.kt'],
             '4.49.0 (casework), Android: an AI draft\'s warning is shown with the draft and said once with its result, and a note that comes with suggested hours is shown under them')
static_check('didFinish utterance: AVSpeechUtterance) {\n        Task { @MainActor in self.noticeFinished(spoken: true) }' in rec442
             and rec442.count('noticeFinished(spoken: false)') == 2
             and begin_fn.index('meta?.spokenNotice = false') < begin_fn.index('synth.speak(u)'),
             'Audit 13: the notice counts as spoken only once it was said to the end')
static_check('meta.closedEarlySaid = false' in recover and 'RecordingStore.takeCutShort(owner: api.userId)' in app442
             and '.alert("A recording ended early"' in app442 and '!lock.locked, !lock.handedOver' in swift_func(app442, 'private func tellCutShort() {'),
             'Audit 14: a recording the app closed during is told once when the app opens, never over the lock')
static_check('if r.shortened == true { shortened = true }' in condense_fn and 'kept.condensedShortened = shortened' in condense_fn
             and 'summary += " " + RecordingRules.shortenedNotice' in generate,
             'Audit 11: a long recording\'s part that was cut to fit is said once with the draft and shown')
voice_rec = (root / 'ios/Sources/VoiceAssistant.swift').read_text()
static_check(voice_rec.count('SessionRecorder.current == nil') == 3
             and 'guard SessionRecorder.current == nil else {' in swift_func(voice_rec, 'func startListening() {'),
             'The voice assistant does not take the microphone or the sound session while a session is recorded')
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
static_check('guard onSpeakers, !self.saidSpeakers else { return }' in rec442 and 'announceQueued(RecordingRules.speakersWarning)' in rec442
             and '.onValueChange(of: issue.message) { _ in focusProblem() }' in ui442
             and 'NotificationCenter.default.post(name: .macRecordingStoppedOnLock, object: nil)' in ui442
             and '.onReceive(NotificationCenter.default.publisher(for: .macRecordingStoppedOnLock))' in lock442,
             '4.42.0 ML1/ML2: the speakers warning is said once; VoiceOver moves when the problem changes and after the lock screen\'s Stop')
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
func fourCC(_ text: String) -> UInt32 { text.utf8.reduce(0) { $0 << 8 | UInt32($1) } }
check(RecordingRules.playsFromSpeakers(transport: 0x626C_746E, dataSource: 0x6973_706B)
      && RecordingRules.playsFromSpeakers(transport: fourCC("bltn"), dataSource: fourCC("espk"))
      && RecordingRules.playsFromSpeakers(transport: fourCC("hdmi"), dataSource: nil)
      && RecordingRules.playsFromSpeakers(transport: fourCC("airp"), dataSource: nil)
      && !RecordingRules.playsFromSpeakers(transport: fourCC("bltn"), dataSource: fourCC("hdpn"))
      && !RecordingRules.playsFromSpeakers(transport: fourCC("bltn"), dataSource: nil)
      && !RecordingRules.playsFromSpeakers(transport: fourCC("usb "), dataSource: nil)
      && !RecordingRules.playsFromSpeakers(transport: fourCC("blue"), dataSource: fourCC("ispk")),
      "headphones are advised for speakers, a display or AirPlay; nothing is said for headphones, USB or Bluetooth")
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
do {
    var w = RecordingRules.MicrophoneWatch()
    check(!w.recorded(seconds: 59, peak: 0) && w.recorded(seconds: 1, peak: 0.0004) && w.silent, "Audit 5: a minute without sound is said")
    check(!w.recorded(seconds: 600, peak: 0), "Audit 5: and only once while it stays silent")
    check(!w.recorded(seconds: 1, peak: 0.0005) && !w.silent, "Audit 5: sound clears it")
    check(!w.recorded(seconds: 59, peak: 0) && w.recorded(seconds: 1, peak: 0), "Audit 5: a new silence is said again")
}
check(RecordingRules.isBluetooth(transport: 0x626C7565) && RecordingRules.isBluetooth(transport: 0x626C6561)
      && !RecordingRules.isBluetooth(transport: 0x75736220) && !RecordingRules.isBluetooth(transport: 0x626C746E), "Audit 10b: Bluetooth (blue, blea) is told from USB and built in")
check(RecordingRules.microphoneRetryDelays.reduce(0, +) == 10, "Audit 10a: 10 seconds of tries")
check(RecordingRules.cutShortMessage(count: 1, clientName: "Synthetic Client", seconds: 720).hasPrefix("Your recording with Synthetic Client ended early because the app closed. 12 minutes of it is kept. It is under Account")
      && RecordingRules.cutShortMessage(count: 2, clientName: "", seconds: 5).hasPrefix("2 of your recordings ended early because the app closed. What was recorded is kept. They are under Account"), "Audit 14: the sentence")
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
             and '.accessibilityLabel(error.map { "\\(label), \\($0)" } ?? label)' in frame and '.errorField(errorName, setsID: false, spokenLabel: SpokenLabel.of(label, help: hint ?? ""))' in frame
             and 'content.accessibilityLabel(SpokenLabel.of(spokenLabel, error: error))' in edit_sheet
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
             and 'MacActions.shared.$findInClients' in list444 and '.macNewCommand("Add Client"' in list444,
             '4.44.0: Command-F puts focus in the Clients search field; Command-N is the add button, under its name (Add Client)')
static_check('OpeningList(ClientRoute.self) {' in record444 and '.routeDestination(for: ClientRoute.self) { route in clientRouteScreen(route) }' in record444
             and 'NavigationLink' not in record444 and 'enum ClientRoute: Hashable {' in clients444
             and all('OpenRow(value: ClientRoute.%s' % k in record444 for k in ('signatures', 'scored', 'competency', 'history', 'timeline', 'track(track.id)'))
             and all('HeadedSection("%s")' % k in record444 for k in ('Contact', 'Client portal', 'Releases of information', 'Progress tools', 'Training tracks'))
             and 'HeadedSection(notesHeader)' in record444,
             '4.44.0: reading down a client record never leaves it (ClientRoute links open when asked); its section titles are headings')
note444 = between(record444, 'HeadedSection(notesHeader) {', '// The record carries the newest 50 notes')
# 4.45.0 (IP1): the same on the iPhone, so the row is no longer one stop there.
static_check(note444.index('.accessibilityElement(children: .ignore)') < note444.index('.accessibilityLabel(noteSummary(note))')
             and 'VoiceOverRows' not in note444 and '#if' not in note444[:note444.index('.accessibilityActions { noteActions(note, open: open) }')].split('Text(note.body)')[1],
             '4.44.0: a note is one element with its Edit button as a sibling, not a labelled group to interact with (4.45.0: on the iPhone too)')

titles444 = {'ClientsView.swift': ['"Filter clients"', '"AI case summary"', '"Survey answers by phone"', '"Follow-up check"',
                                   'editNote != nil ? "Edit note"'],
             'ClientEditSheet.swift': ['existing == nil ? "New client" : "Edit client"', '"Record a tech assessment"', '"AI goal suggestions (draft)"'],
             'ScheduleView.swift': ['"New session"', '"Complete session"', '"Move session"', '"Schedule a group session"', '"Record attendance"'],
             'BookingsView.swift': ['"New booking"'], 'WaitlistView.swift': ['"Update waitlist entry"']}
form444 = between(src444['ClientEditSheet.swift'], 'struct ErrorFocusForm<Content: View>: View {', '\n}\n')
static_check('var title: String? = nil' in form444 and '#if os(macOS)\n                if let title { Section { MacSheetTitle(title) } }\n                #else' in form444
             and all('ErrorFocusForm(inNavigationStack: true, error: error, title: ' + t in src444[f] for f, ts in titles444.items() for t in ts)
             and all('ErrorFocusForm(inNavigationStack: true, error: error) {' not in src444[f] for f in titles444),
             '4.44.0: every sheet in Clients, Schedule, Bookings and Waitlist shows and reads its name as a heading on the Mac')

search444 = src444['SearchView.swift']
static_check('enum SearchRoute: Hashable {' in search444 and 'OpeningList(SearchRoute.self) {' in search444
             and '.routeDestination(for: SearchRoute.self) { route in' in search444 and 'case .client(let id): ClientDetailView(clientId: id)' in search444
             and 'NavigationLink' not in search444 and 'HeadedSection(group.heading)' in search444
             and '.searchable(text: $query, isPresented: $fieldFocused' in search444 and 'MacActions.shared.$findInSearch' in search444,
             '4.44.0: Search results open on the Mac (clients and notes too, through SearchRoute), only when asked; focus starts in the search field')

# 4.45.0 (MC4): Back asks first when the screen in front holds unsaved changes.
static_check('Button("Back") { MacUnsaved.shared.leaving(backOnly: true) { MacBack.shared.back() } }\n                .keyboardShortcut("[", modifiers: .command)\n                .disabled(!ready || !back.canGoBack)' in mac444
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
             and 'Text("Record links open the website inside the app, where you may need to sign in.")' in actions444,
             '4.44.0: the Action center opens rows only when asked; on the Mac the Today lines go to the Schedule section (no second stack inside the Dashboard)')

refs444 = src444['ReferralsView.swift']
static_check('RoutedStack {\n            OpeningList(Int.self) {' in refs444 and 'OpenRow(value: referral.id) {' in refs444
             and 'OpenButton(value: ReferralsRoute.waitlist)' in refs444 and 'NavigationLink' not in between(refs444, 'struct ReferralsView: View {', 'private func load(announcing')
             and '.helpInLabel(Platform.isMac ? "" : Self.counselorEmailHelp, label: ' in refs444 and '.accessibilityHidden(!Platform.isMac)' in refs444,
             '4.44.0: Referrals is an OpeningList and its Waitlist opens on the path; on the Mac the help is read, not left in hints')
sched444 = src444['ScheduleView.swift']
static_check('RoutedStack {\n            ScrollViewReader { proxy in' in sched444 and 'OpenButton(value: ScheduleRoute.client(cid))' in sched444
             and 'NavigationLink(destination: ClientDetailView' not in sched444
             and '#if os(macOS)\n        .ignore\n        #else\n        VoiceOverRows.children' in sched444
             and all('.accessibilityAddTraits(.isHeader)' in between(sched444, k, '}') for k in ('Text("Notes to write', 'Text("Ended — awaiting', 'Text("\\(group.title) (')),
             '4.44.0: Schedule opens a record with a button in the row; on the Mac a session is one element with its buttons after it; day titles are headings')
wait444 = src444['WaitlistView.swift']
# 4.45.0 (IP1): one row for the Mac and the iPhone.
mac_wait444 = between(wait444, '    @ViewBuilder private func row(_ item: WaitlistItem) -> some View {', '\n    }\n')
static_check('Double-tap' not in mac_wait444 and 'accessibilityHint' not in mac_wait444 and 'updateButton(item)' in mac_wait444
             and '.accessibilityElement(children: .ignore)' in mac_wait444 and '#if' not in mac_wait444 and 'VoiceOverRows' not in wait444,
             '4.44.0: a waitlist entry is one element with Update after it, and no "Double-tap" hint (4.45.0: on the iPhone too)')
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
             and 'Text("Students (\\(d.members.count))").macSectionHeading().accessibilityAddTraits(.isHeader)' in tools444['ProgramsView.swift'],
             '4.44.0: the tool screens\' section titles are headings on the Mac too (HeadedSection, or the heading trait)')

# Long text: one LongTextBox, a TextEditor on both (coordinator decision: a multi-line field on
# the Mac lets Return save the sheet mid-paragraph; Control-Tab leaves a text view).
_long444 = between(tools444['AIToolsView.swift'], 'struct LongTextBox: View {', '\n}\n')
static_check(not any('TextEditor(' in t for n, t in swift_sources.items() if n != 'AIToolsView.swift')
             # 4.45.0 (MC2): ParagraphField, in the same file, is the Mac's text box for the fields that
             # were multi-line TextFields (see the 4.45.0 block).
             and tools444['AIToolsView.swift'].count('TextEditor(') == 2
             and 'TextEditor(text: $text).frame(minHeight: minHeight)' in _long444
             and 'TextField(' not in _long444 and '#if' not in _long444
             and sum(t.count('LongTextBox(') for t in tools444.values()) == 10,
             '4.44.0: every long text box is a LongTextBox, a TextEditor on the iPhone and the Mac (Return never saves the sheet mid-paragraph)')

# Rows with buttons: the words are one item and the buttons the next items, never a labelled
# group around them. 4.45.0 (IP1): on the iPhone too; a row is no longer one stop that hides its
# buttons behind the Actions rotor, which keeps the same actions as a shortcut (onPhoneRow).
_rowfiles444 = ('IncidentsView.swift', 'FollowupsView.swift', 'PortalRequestsView.swift', 'DocumentsAndHomework.swift',
                'ProcurementView.swift', 'ProgramsView.swift')
static_check(all('VoiceOverRows.children' not in tools444[f] for f in _rowfiles444)
             and all(re.search(r'\n\s*(//[^\n]*\n\s*)*\.accessibility(Element\(children: \.ignore\)|Label\(|Focused\()[^\n]*\n(\s*\.accessibility[^\n]*\n)*\s*\.onPhoneRow \{', tools444[f])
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
             # 4.45.0 (MC1): the window is no longer built afresh after a lock that hid a sheet.
             and 'MacMainView().id(api.userId)\n' in root444 and 'closedWindows' not in root444 and 'MainTabs().id(api.userId)' in root444,
             '4.44.0: the Mac window stays built under the lock, invisible, hidden from VoiceOver, disabled and not hit; the lock screen is opaque above it')
# 4.45.0 (MC1): a lock no longer closes a sheet (that discarded what was typed in it); it hides it
# and shows it again after the unlock. The 4.45.0 block checks how. The re-auth window keeps its id.
static_check('window.identifier = Self.windowID' in lock444 and 'putAwayOtherWindows' not in lock444 and lock444.count('endSheet') == 1
             and 'sheet.sheetParent?.endSheet(sheet)' in between(lock444, 'ReauthPresenter', '\n}\n'),
             '4.44.0 as changed by 4.45.0: a lock ends no sheet; the re-auth window keeps its identifier')
static_check("main.observe(\\.title" in lock444 and 'guard locked, window.title != appDisplayName else { return }' in lock444
             and 'window.title = appDisplayName' in lock444 and 'titleObservation?.invalidate()' in between(lock444, 'private func releaseTitle()', '\n    }\n')
             and 'holdTitle()' in between(lock444, 'private func refresh() {', '\n    }\n'),
             '4.44.0: while locked the window title (Window menu, Dock menu, VoiceOver) stays the app\'s name, whatever the screen underneath sets')
# 4.45.0 (MC1): the focus is saved with the caret (SavedFocus), for the window and each hidden sheet.
static_check('focusBeforeLock = savedFocus(of: main)' in lock444 and 'window.makeFirstResponder(view)' in lock444,
             '4.44.0: after the unlock, what had the keyboard focus has it again')

# Rows: on the Mac the words are one item and the buttons the items beside them.
helpers444 = sh444['AccessibilityHelpers.swift']
# 4.45.0 (IP1): rowSummary (was macRowSummary) on both platforms; onPhoneRow only adds the
# iPhone's rotor shortcuts and long-press menus.
static_check('func onPhoneRow<V: View>(@ViewBuilder _ apply: (Self) -> V) -> some View {\n        #if os(macOS)\n        self\n        #else\n        apply(self)'
             in helpers444 and 'accessibilityElement(children: .ignore).accessibilityLabel(label)' in between(helpers444, 'func rowSummary(', '\n    }\n')
             and 'macRowSummary(' not in ''.join(sh444.values()),
             '4.44.0: rowSummary makes a row\'s words one item (4.45.0: on the iPhone too); onPhoneRow adds only the iPhone\'s shortcuts')
_shellrows444 = ('EquipmentView.swift', 'TrackDetailView.swift', 'DocumentsToSign.swift', 'AccountView.swift')
_bare444 = [(f, sh444[f][:m.start()].count('\n') + 1) for f in _shellrows444
            for m in re.finditer(r'\.accessibilityElement\(children: VoiceOverRows\.children\)', sh444[f])]
static_check(not _bare444 and sum(sh444[f].count('.onPhoneRow {') for f in _shellrows444) >= 10
             and sum(sh444[f].count('.rowSummary(') for f in _shellrows444) >= 8,
             '4.44.0: Equipment, tracks, Documents to sign and Account rows are no labelled groups (4.45.0: on the iPhone too) %s' % _bare444)
alerts444 = between(sh444['NotificationsView.swift'], '@ViewBuilder private func row(_ item: AlertItem) -> some View {', '\n    }\n')
_macalert444 = alerts444[alerts444.index('#if os(macOS)'):alerts444.index('#else')]
static_check('Label("Mark as read", systemImage: "checkmark.circle")' in _macalert444 and 'VoiceOverRows' not in _macalert444
             and 'Opens the website page in the app' in _macalert444 and 'accessibilityHint' not in _macalert444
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
             and 'nonisolated static func readerWait(_ text: String) -> TimeInterval { 2.5 + Double(text.count) / 12 }' in voice444
             and 'nonisolated static let readerWaitLimit: TimeInterval = 60' in voice444 and 'let fallback = min(180, 6 + Double(text.count) / 4)' in voice444
             and '$0.keyboardShortcut("m", modifiers: [.command, .shift])' in voice444
             and voice444.count('Platform.pointerWords(') == 14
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
             and _lk.index('holdTitle()\n            hideOtherWindows()') > 0
             and 'lock.handedOver || lock.locked ? .hidden : .automatic' in (root / 'ios/Mac/MacApp.swift').read_text(),
             '4.44.0: a sheet opened while locked is hidden (4.45.0: not closed), the toolbar is hidden and the title kept for the unlock')

# 4.44.1 Mac accessibility: found with the real Mac app and its accessibility tree (static).
_nav4441 = _src444['MacNavigation.swift']
_all4441 = {n: t for n, t in swift_sources.items() if n != 'MacNavigation.swift'}
static_check('private struct RoutedDestination<V: Hashable, D: View>: ViewModifier' in _nav4441
             and 'destination(value).environment(\\.stackRouter, router)' in _nav4441
             and 'self[StackRouterKey.self] ?? FrontRouter.current' in _nav4441
             and 'FrontRouter.current = front?.router ?? targets.last(where: { $0.router != nil })?.router' in _nav4441
             and not [n for n, t in _all4441.items() if '.navigationDestination(' in t]
             and 'destination().environment(\\.stackRouter, router)' in _nav4441
             and sum(t.count('.pushedDestination(isPresented:') for t in _all4441.values()) == 13   # 4.45.0 I2: opensCreated (Parity445I2.swift); 4.49.0: a website page pushed from a screen (WebsitePages.swift), and a casework screen (CaseworkViews.swift)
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

# 4.45.0 Mac AAA: the Mac findings of the WCAG 2.2 AAA review (static).
_s445 = {p.name: p.read_text() for p in (root / 'ios/Sources').glob('*.swift')}
_lock445 = (root / 'ios/Mac/MacAppLock.swift').read_text()
_mac445 = (root / 'ios/Mac/MacApp.swift').read_text()
_nav445 = _s445['MacNavigation.swift']
_hide445 = between(_lock445, 'private func hideOtherWindows() {', '\n    }\n')
static_check('if window.isSheet || window.sheetParent != nil {\n                hide(window)' in _hide445
             and _lock445.count('endSheet') == 1 and 'closedWindows' not in _lock445 and 'closedWindows' not in _s445['CaseManagementApp.swift']
             and 'private func showHiddenWindows()' in _lock445 and 'private func restoreFocus(' in _lock445
             and 'private func savedFocus(of window: NSWindow) -> SavedFocus?' in _lock445
             and 'final class MacLockWindow: NSWindow' in _lock445 and 'if main.attachedSheet != nil { showLockWindow(over: main) }' in _hide445,
             '4.45.0 MC1: the lock hides an open sheet and shows it again after the unlock, with what was typed, the focus and the caret; nothing typed is discarded')
static_check('.accessibilityHidden(lock.lockWindowShown)' in _lock445 or 'lockWindowShown' in between(_lock445, 'struct MacLockCover<Content: View>: View {', '\n}\n'),
             '4.45.0 MC1: with a sheet hidden, the lock screen is the lock window above it (one Unlock for VoiceOver, with the keyboard)')
_para445 = between(_s445['AIToolsView.swift'], 'struct ParagraphField: View {', '\n}\n')
static_check('#if os(macOS)' in _para445 and 'TextEditor(text: $text)' in _para445 and 'TextField(' in _para445 and 'axis: .vertical' in _para445
             and sum(t.count('ParagraphField(') for t in _s445.values()) >= 15
             and 'selectNextKeyView' in _mac445 and 'selectPreviousKeyView' in _mac445 and 'enum MacKeys' in _mac445,
             '4.45.0 MC2: on the Mac the paragraph fields are text boxes (Return is a new line, not Save); Tab and Shift-Tab leave them; the iPhone keeps its fields')
_scroll445 = between(_s445['ClientEditSheet.swift'], 'struct MacScrollingForm: ViewModifier {', '\n}\n')
static_check('.formStyle(.grouped)' in _scroll445 and 'MacFormSize.idealHeight' in _scroll445
             and '.macScrollingForm()' in between(_s445['ClientEditSheet.swift'], 'struct ErrorFocusForm', '\n}\n')
             and 'func macCaptioned() -> some View' in _s445['ClientEditSheet.swift'] and 'func macCaptionedTitle(' in _s445['ClientEditSheet.swift'],
             '4.45.0 MC3: on the Mac a form scrolls inside its sheet (its buttons stay in reach on a small screen) and each field has one visible, spoken name')
static_check('final class MacUnsaved: ObservableObject' in _nav445 and 'func macUnsavedChanges(' in _nav445
             and 'unsaved.leaving {' in _mac445 and 'Button("Discard changes", role: .destructive)' in _mac445 and 'Button("Keep editing", role: .cancel)' in _mac445
             and all('.macUnsavedChanges(' in _s445[n] for n in ('AccommodationsView.swift', 'CompetencyView.swift', 'TrackDetailView.swift', 'AIToolsView.swift', 'MessagesView.swift')),
             '4.45.0 MC4: leaving a screen with unsaved changes (another section, Search, the sidebar, Go › Back) asks first and names what would be lost')
_side445 = between(_mac445, 'struct MacSidebar: View {', '\n}\n')
static_check('List(selection: $highlighted)' in _side445 and 'primaryAction:' in _side445 and '.accessibilityAction { open(section) }' in _side445
             and '.accessibilityValue(shown == section ? "showing" : "")' in _side445 and '.isLink' not in _side445,
             '4.45.0 MC4: arrowing or moving VoiceOver through the sidebar only selects; Return, a click or a press shows the section')
static_check('struct ChoosingList<V: Hashable, Content: View>: View' in _nav445 and 'struct ChoiceRow<V: Hashable, Label: View>: View' in _nav445
             and 'ChoosingList(Choice.self' in _s445['BookingsView.swift'] and 'ChoosingList(Int.self' in _s445['TrackDetailView.swift'],
             '4.45.0 MC5: the client chooser and the goal templates are chosen with the arrow keys and Return on the Mac')
static_check('OpenButton(value: GoalFormRoute.templates)' in _s445['TrackDetailView.swift'] and 'Button("Back to the goal")' in _s445['TrackDetailView.swift']
             and '.macRouteDestination(for: GoalFormRoute.self)' in _s445['TrackDetailView.swift']
             and '.macRouteDestination(for: AccountRoute.self)' in _s445['AccountView.swift']
             and '.macRouteDestination(for: AuthorizationRoute.self)' in _s445['AuthorizationsView.swift'],
             '4.45.0 MC6/MC8: on the Mac the goal templates, the Account screens and the authorization review open on the path, with a way back')
static_check('final class MacScreenCommands: ObservableObject' in _nav445 and 'CommandMenu("Actions")' in _mac445
             and 'Button("No Actions for This Screen") {}.disabled(true)' in _mac445
             and '.macCommands(clientCommands)' in _s445['ClientsView.swift'] and 'MacCommand("Add Note", key: "n", shift: true)' in _s445['ClientsView.swift']
             and all('.macCommands(' in _s445[n] for n in ('TasksView.swift', 'IncidentsView.swift', 'ScheduleView.swift', 'TrackDetailView.swift', 'DashboardView.swift'))
             and sum(t.count('.macNewCommand(') for t in _s445.values()) >= 12
             and not [n for n, t in _s445.items() if re.search(r'Image\(systemName: "plus"\) \}\.accessibilityLabel\("[^"]+"\)(?!\.macHelp\()', t)],
             '4.45.0 MC9: a screen\'s toolbar actions are in the Actions menu or File › New by name; an icon-only toolbar button shows its name on hover')
_hint445 = {n: t.count('.accessibilityHint(') for n, t in _s445.items() if '.accessibilityHint(' in t}
static_check('func helpInLabel(_ help: String, label: String? = nil, inputLabels: [String]? = nil) -> some View' in _s445['AccessibilityHelpers.swift']
             # The four iPhone hints left by the Mac pass are gone too (4.45.0 iPhone, IP1 and IP19):
             # only helpInLabel's own fallback for iOS 17 and macOS 14 is a hint.
             and _hint445 == {'AccessibilityHelpers.swift': 1}
             and sum(t.count('.helpInLabel(') for t in _s445.values()) >= 60,
             '4.45.0 MC10 (and the iPhone\'s IP19): help is part of the label (helpInLabel), not a hint VoiceOver may not read; no screen has a hint left')
static_check('HeadedSection(loaded ? "Documents (\\(documents.count))" : "Documents") {' in _s445['DocumentsAndHomework.swift']
             and ': "Matching templates").macSectionHeading()\n                    .accessibilityAddTraits(.isHeader)' in _s445['TrackDetailView.swift'],
             '4.45.0 MC11: the client record\'s Documents title and the goal templates title are headings')
_red445 = between(_s445['API.swift'], 'static let alertRed = Color(UIColor { traits in', '})')
static_check('#if os(macOS)' in _red445 and 'UIColor(red: 140/255, green: 24/255, blue: 24/255, alpha: 1)' in _red445
             and 'UIColor(red: 255/255, green: 176/255, blue: 169/255, alpha: 1)' in _red445
             and 'UIColor(red: 155/255, green: 28/255, blue: 28/255, alpha: 1)' in _red445
             and '#if os(macOS)\nprivate let complianceAlertRed = Color.alertRed' in _s445['ComplianceView.swift']
             and '.border(Color.fieldBorder, width: 2)' in _s445['SignatureView.swift'],
             '4.45.0 MC12: on the Mac the error red is 7:1 on the window background in light and dark; the signature pad\'s edge is 3:1')
static_check('A11y.announce(message, queued: Platform.isMac)' in between(_s445['CaseManagementApp.swift'], 'func announceAfterDismiss(', '\n}\n'),
             '4.45.0 MC14: on the Mac the result said after a sheet closes waits its turn and does not cut off the item VoiceOver lands on')
static_check('Menu("Transformations")' in _mac445 and 'Menu("Speech")' in _mac445 and '"uppercaseWord:"' in _mac445 and '"startSpeaking:"' in _mac445,
             '4.45.0 MC15: Edit has Transformations and Speech')

# ---- 4.45.0 iPhone AAA (WCAG 2.2 AAA review of the iPhone app, findings IP1 to IP22) ----
_ip445 = {p.name: p.read_text() for p in (root / 'ios/Sources').glob('*.swift')}
_iph445 = _ip445['AccessibilityHelpers.swift']
_all445 = ''.join(_ip445.values())
# IP1: nothing is reached only through the Actions rotor: a row's words are one stop and its
# buttons the next stops; the rotor keeps the same actions as a shortcut.
static_check('func rowSummary(_ label: String) -> some View {' in _iph445
             # Left: the helper itself, a row that is itself the button (DocReviewView), and the
             # summary stops of Schedule and Tasks, whose buttons were already siblings (4.35.0).
             and all('.accessibilityElement(children: VoiceOverRows.children)' not in t for f, t in _ip445.items() if f != 'DocReviewView.swift')
             and 'hidesRowButtons' not in _all445
             and 'The buttons for this row come next. They are also in the Actions rotor.' in _iph445
             and '.accessibilityLabel("Mark as read: \\(item.message)")' in _ip445['NotificationsView.swift']
             and 'Label("Open client record", systemImage: "person.crop.circle")' in _ip445['PortalRequestsView.swift'],
             '4.45.0 IP1 (and IP6): on the iPhone a row\'s buttons are VoiceOver stops after its words, not rotor-only actions; an alert has a Mark as read button and a client request an Open client record button')
# IP2 and IP8: destructive buttons in content use the app's reds, 7:1 on a row and on a bordered fill.
_destructive445 = between(_iph445, '@ViewBuilder func destructiveTint() -> some View {', '\n    }\n')
_label445 = between(_ip445['API.swift'], 'static let destructiveLabel = Color(UIColor { traits in', '})')
static_check('self.tint(Color.alertFill).foregroundStyle(Color.destructiveLabel)' in _destructive445 and '#if os(macOS)\n        self\n' in _destructive445
             and 'UIColor(red: 255/255, green: 194/255, blue: 188/255, alpha: 1)' in _label445 and 'UIColor(red: 107/255, green: 18/255, blue: 18/255, alpha: 1)' in _label445
             and sum(t.count('.destructiveTint()') for t in _ip445.values()) >= 29,
             '4.45.0 IP2, IP8: a destructive button in a list or form is #6B1212 (light) or #FFC2BC (dark) on a dark red tint, 7:1 on a row and on a bordered fill')
static_check('.tint(Color.tealFill)' in _ip445['InvoicesView.swift'] and 'static let tealFill = Color(red: 7/255, green: 74/255, blue: 68/255)' in _ip445['API.swift'],
             '4.45.0 IP3: the Mark submitted swipe button is white on dark teal in both appearances')
# A tile's fill is a named colour: `.quaternary` under the app's two-level text style was drawn
# as the secondary text colour, dark grey under black text (seen in the simulator).
static_check('.background(.quaternary' not in _all445 and 'AnyShapeStyle(Color(uiColor: .quaternarySystemFill))' in _ip445['API.swift']
             and _all445.count('.background(.tileFill, in:') >= 14,
             '4.45.0 iPhone: dashboard tiles and quiet panels use the system fill colour by name, so their text keeps its contrast')
# IP4: a visible caption on every field that had only a placeholder.
static_check('CaptionedField(label: "Invoice month"' in _ip445['InvoicesView.swift'] and 'struct PortalOutcomeSheet: View {' in _ip445['PortalRequestsView.swift']
             and 'Outcome the client sees (required)' in _ip445['PortalRequestsView.swift'],
             '4.45.0 IP4: the invoice filters and the client request outcome have visible captions; the outcome is typed in a sheet on the iPhone, not an alert')
# IP5: refresh without a pull.
_refresh445 = between(_iph445, 'struct PhoneRefreshable: ViewModifier {', '\n}\n')
static_check('modifier(PhoneRefreshable(action: action))' in _ip445['PlatformCompat.swift'] and '.refreshable { await action() }' in _refresh445
             and 'ToolbarItem(placement: .secondaryAction)' in _refresh445 and 'A11y.announce("Finished refreshing.", queued: true)' in _refresh445,
             '4.45.0 IP5: every list that pulls to refresh also has a Refresh button, which says when it is done')
static_check('func phoneTarget() -> some View' in _iph445 and '.frame(minHeight: 44)' in between(_iph445, 'func phoneTarget() -> some View', '\n    }\n')
             and _ip445['SignatureView.swift'].count('.controlSize(.largeTarget)') >= 1 and '.phoneTarget()' in _ip445['VoiceAssistant.swift'],
             '4.45.0 IP7: the signature buttons and the voice assistant options are at least 44 points tall')
_switch445 = between(_ip445['API.swift'], 'static let switchOn = Color(UIColor { traits in', '})')
static_check('.toggleStyle(BrandSwitchStyle())' in _ip445['CaseManagementApp.swift'] and '.tint(Color.switchOn)' in between(_iph445, 'struct BrandSwitchStyle: ToggleStyle {', '\n}\n')
             and 'UIColor(red: 85/255, green: 132/255, blue: 232/255, alpha: 1)' in _switch445,
             '4.45.0 IP9: an "on" switch in the dark appearance has a #5584E8 track, 3.6:1 under its white knob')
_dark445 = between(_ip445['API.swift'], 'static let alertRed = Color(UIColor { traits in', '})')
static_check(_dark445.count('UIColor(red: 255/255, green: 176/255, blue: 169/255, alpha: 1)') == 2 and '255/255, green: 154/255' not in _dark445,
             '4.45.0 IP8: the iPhone\'s dark warning red is #FFB0A9, 7.99:1 on a sheet row')
static_check('The app locks after 2 minutes in the background.' in _ip445['AccountView.swift']
             and all('for 14 days' in _ip445[f] for f in ('ClientsView.swift', 'FollowupsView.swift', 'WaitlistView.swift'))
             and 'There is a 30-day limit' in _ip445['DashboardView.swift'],
             '4.45.0 IP10: the app says its time limits before they run out (the 2-minute lock, 14-day drafts, 30-day offline entries)')
_rec445 = _ip445['SessionRecording.swift']
static_check('static let limitWarningSeconds = maxSeconds - 600' in _rec445 and 'saidLimitWarning' in _rec445
             and 'RecordingRules.limitInConsent' in _ip445['ClientsView.swift'],
             '4.45.0 IP11: the 6-hour recording limit is said at consent and 10 minutes before it stops the recording')
static_check('struct CopiedNotice: View {' in _iph445 and sum(t.count('CopiedNotice(') for t in _ip445.values()) >= 5,
             '4.45.0 IP12: "Copied" is shown on screen as well as spoken')
_va445 = _ip445['VoiceAssistant.swift']
static_check('nonisolated static let listenToneKey = "voiceListenTone"' in _va445 and 'AudioServicesPlaySystemSound(pendingConfirm != nil ? 1111 : 1113)' in _va445,
             '4.45.0 IP13: the voice assistant can play a tone when it starts listening (off until chosen)')
static_check('Text("Text of the recording")' in _rec445 and 'upload' not in between(_rec445, 'Text("Text of the recording")', '\n        }\n').lower(),
             '4.45.0 IP14: a recording\'s player shows its position in words and the text of the recording')
static_check(all('.discardChangesGuard' in _ip445[f] for f in ('ATServicesView.swift', 'ProgramsView.swift', 'TrainingView.swift', 'ScheduleView.swift', 'ContractsView.swift', 'TrackDetailView.swift', 'PortalRequestsView.swift')),
             '4.45.0 IP15: six more sheets ask before discarding what was typed')
static_check('func readingText() -> some View { modifier(ReadingText()) }' in _iph445 and sum(t.count('.readingText()') for t in _ip445.values()) >= 7,
             '4.45.0 IP16: long text (articles, documents, notes, reports, transcripts) has wider line spacing and a 640-point measure on the iPhone')
static_check('return "no date"' in between(_ip445['CaseManagementApp.swift'], 'func formatDate(_ raw: String?) -> String {', '\n}\n')
             and '"DOB' not in _all445 and '"PO #' not in _all445 and 'LabeledContent("Purchase order number"' in _ip445['ProcurementView.swift'],
             '4.45.0 IP18: Date of birth, Purchase order number and "no date" in words, not DOB, PO # and a dash')
static_check('.lineLimit(2)' not in between(_ip445['LogHoursView.swift'], 'IP20', '\n        }\n') and 'IP20' in _ip445['LogHoursView.swift'] and 'IP20' in _ip445['ScheduleView.swift'],
             '4.45.0 IP20: a goal\'s name in a goal picker is not cut off after two lines')
static_check(all(k in _all445 for k in ('.accessibilityLabel("Add deliverable")', '.accessibilityLabel("Add equipment")', '.accessibilityLabel("Add quote")', '.accessibilityLabel("Add goal")')),
             '4.45.0 IP22: toolbar buttons that showed only "Add" say what they add')

# ---- 4.45.0 parity I2 (workspace and services: what the Android app had and the iPhone and Mac lacked) ----
_i2 = {p.name: p.read_text() for p in (root / 'ios/Sources').glob('*.swift')}
_i2sched = _i2['ScheduleView.swift']
_i2complete = between(_i2sched, '    private func complete(_ session: Session, signature: String? = nil', '\n    }\n\n')
static_check('} catch APIError.network {' in _i2complete
             and 'try api.enqueue("complete_session", body: queued, label: "Session completed, \\(formatDateTime(session.startAt))")' in _i2complete
             and 'offlineBody = body\n            let result: CompleteSessionReply = try await api.call("complete_session"' in _i2complete
             and 'completedOffline.insert(session.id)' in _i2complete and 'Self.offlineNoteTarget(session)' in _i2complete,
             '4.45.0 I2: a session completed with no signal is kept on the phone with its hours, miles, goal, signature and the same retry key, and its case note opens next')
static_check('static func queuedCompletions(_ entries: [API.PendingCall]) -> Set<Int>' in _i2sched
             and 'let completeBusy = completing.contains(session.id) || waiting' in _i2sched
             and 'let busy = completing.contains(session.id) || offlineSince != nil || waiting' in _i2sched
             and '.disabled(completeBusy)' in _i2sched
             and 'static let completedOfflineText = "Completed offline — will sync when connected"' in _i2sched,
             '4.45.0 I2: Mark completed works on the saved copy of the schedule; a session waiting to sync says so and offers no second outcome')
_i2queue = between(_i2['API.swift'], 'struct PendingCall: Codable, Identifiable {', '    @Published var pendingSync')
static_check('case "complete_session": return "Session completed with no signal"' in _i2queue
             and 'lines.append(value("signature_b64") == nil ? "No drawn signature" : "With the client\'s drawn signature")' in _i2queue,
             '4.45.0 I2: an offline completion is listed in words on Offline entries, its signature only as drawn or not')
static_check('groupSizes[session.id]' in _i2sched and 'Text("Group of \\(size)")' in _i2sched and 'parts.append("Group of \\(size)")' in _i2sched
             and 'let groupSize: Int?' in _i2sched,
             '4.45.0 I2: a group sitting\'s row shows and says how many clients are in it')
_i2ws = _i2['AccommodationsView.swift']
static_check('"Reload, keeping my changes"' in _i2ws and 'private func reloadKeepingChanges() async' in _i2ws
             and 'b["orig"] = Dictionary(uniqueKeysWithValues: zip(Self.fieldKeys, was))' in _i2ws
             and 'refusedForConflict = (reply["conflict"] as? Bool) == true' in _i2ws
             and 'static func mergeReloaded(current: String, was: String, now: String) -> String' in _i2ws
             and 'Read again. The other changes are now shown, and what you changed here is kept. Check the form, then save again.' in _i2ws
             and '.helpInLabel("Shows the other person\'s changes.' in _i2ws,
             '4.45.0 I2: a worksite assessment someone else saved meanwhile offers "Reload, keeping my changes"; typed fields stay and the others take the saved values')
_i2msg = _i2['MessagesView.swift']
static_check('"Send this as a text message to \\(name) too?"' in _i2msg and 'Button("Send both") { Task { await send() } }' in _i2msg
             and 'Button("Do not send yet", role: .cancel)' in _i2msg
             and 'if channel == "client" && byText && textEnabled && textBlocked == nil { askingText = true }' in _i2msg,
             '4.45.0 I2: a message that also goes as a text asks first, naming the client')
_i2ref = _i2['ReferralsView.swift']
static_check('"Close the referral for \\(name)?"' in _i2ref and 'Button("Close referral") { showCloseConfirm = true }' in _i2ref
             and 'Button("Close the referral") { Task { await closeReferral() } }' in _i2ref
             and 'LabeledContent("Reference number", value: reference)' in _i2ref,
             '4.45.0 I2: closing a referral asks first, naming the person; the referral shows its reference number')
static_check('let clientId: Int?' in between(_i2ref, 'struct ConvertReferralResponse: Decodable {', '\n}\n')
             and '.opensCreated($convertedClientId, route: { ReferralClientRoute(clientId: $0) }) { id in ClientDetailView(clientId: id) }' in _i2ref
             and '.macRouteDestination(for: ReferralClientRoute.self)' in _i2ref,
             '4.45.0 I2: converting a referral opens the new client record (on the Mac through the stack\'s path)')
_i2dash = _i2['DashboardView.swift']
static_check('Text("Referral deadlines, last 90 days")' in _i2dash and 'struct ReferralDeadlinePanel: Decodable {' in _i2dash
             and all(k in _i2dash for k in ('contactedLate', 'overdueNow', 'assessedOnTime', 'assessedLate'))
             and 'var worthShowing: Bool { referrals > 0 || overdueNow > 0 }' in _i2dash
             and 'SectionLink("referrals") { ReferralsView() } label: { dashboardRow(deadlines.waitingLine) }' in _i2dash,
             '4.45.0 I2: the Dashboard has the referral-deadline panel in full: contacted, waiting and overdue, assessed')
static_check('left out to fit, so the evidence is incomplete.' in _i2dash and 'omitted = r.omitted' in _i2dash
             and 'briefingOmittedText(r.omitted).map { " " + $0 }' in _i2dash,
             '4.45.0 I2: an AI case briefing says and shows how many records were left out')
_i2proc = _i2['ProcurementView.swift']
static_check('HeadedSection("Open (\\(openRows.count))")' in _i2proc and 'HeadedSection("Closed (\\(closedRows.count))")' in _i2proc
             and 'r.status + (r.authorizedAmount.map { ", authorized " + money($0) } ?? "")' in _i2proc
             and 'requestRows("request-open", openRows)' in _i2proc and 'requestRows("request-closed", closedRows)' in _i2proc,
             '4.45.0 I2: device requests are grouped Open and Closed with counts, each row with its authorized amount')
static_check('static func shortenedNotice(count: Int) -> String' in _i2proc and 'if r.shortened == true || justification.unicodeScalars.count > 4000 {' in _i2proc,
             '4.45.0 I2: a justification draft too long for 4,000 characters is said and shown')
_i2new = _i2['Parity445I2.swift']
static_check('struct CreatedRecordReply: Decodable {' in _i2new and 'router?.open(route(new))' in _i2new
             and '.navigationDestination(' not in _i2new and 'content.pushedDestination(isPresented:' in _i2new
             and all('.opensCreated($openCreatedId' in _i2[f] and 'let r: CreatedRecordReply = try await api.call("%s"' % a in _i2[f]
                     and 'announceAfterDismiss(createdAndOpenText(' in _i2[f]
                     for f, a in (('ProcurementView.swift', 'add_device_request'), ('AccommodationsView.swift', 'add_worksite'),
                                  ('ProgramsView.swift', 'add_cohort'), ('ContractsView.swift', 'add_contract'))),
             '4.45.0 I2: a new device request, worksite assessment, cohort or contract opens once its sheet has closed, said once')
_i2eq = _i2['EquipmentView.swift']
static_check('LabeledContent("Category", value: d.item.category)' in _i2eq and '.accessibilityLabel("Notes: \\(n)")' in _i2eq
             and 'countedHeading("Service history", shown: d.maintenance.count, total: d.maintenanceTotal)' in _i2eq
             and 'The older entries are on the website\'s equipment page.' in _i2eq and 'Text("By \\(by)")' in _i2eq,
             '4.45.0 I2: an equipment item shows its category, notes, who did each service and how many service entries there are in all')
_i2kb = _i2['KnowledgeView.swift']
static_check('kbMeta(category: a.category, updated: a.updatedAt, author: a.author)' in between(_i2kb, 'ScopedForEach("article", articles)', '.routeDestination(')
             and 'author = (try? c.decodeIfPresent(String.self, forKey: .author)) ?? nil' in _i2kb,
             '4.45.0 I2: a knowledge base row has the article\'s category, date and author')
_i2cred = between(_i2['TrainingView.swift'], 'struct CredentialEditView: View {', '\n}\n')
static_check('TypedDateField("Date issued", day: $issued, entries: typed, allowsEmpty: true, latest: Date())' in _i2cred
             and 'TypedDateField("Expires on", day: $expires, entries: typed, allowsEmpty: true)' in _i2cred
             and 'if typed.refuses(&error) { return }' in _i2cred and 'year-month-day, optional' not in _i2cred,
             '4.45.0 I2: a credential\'s dates are typed date boxes')
_i2inc = _i2['IncidentsView.swift']
static_check('todayText = (try? c.decodeIfPresent(String.self, forKey: .todayText)) ?? nil' in _i2inc and 'var today: Date? { todayText.flatMap { APIDate.strictDay($0) } }' in _i2inc
             and 'if let today = choices?.today.map(APIDate.day) {' in _i2inc and 'if APIDate.day(discovered) > today {' in _i2inc
             and 'if knowsOccurred, APIDate.day(occurred) > today {' in _i2inc and 'discovered = today' in _i2inc
             and "'today' => date('Y-m-d')" in php('inc/api_436.php'),
             '4.45.0 I2: a privacy incident opens on the server\'s today, and a date after it is refused on its field before sending')
_i2at = between(_i2['ATServicesView.swift'], 'struct ATIssueSheet: View {', '\n}\n')
static_check('body["idem_key"] = idem.key(for: body)' in _i2at and 'idem.answered(); onSave("Equipment issued.")' in _i2at and 'idem.failed(error)' in _i2at
             and '"idem_key": key' in _i2['UploadDocumentSheet.swift'],
             '4.45.0 I2: lending from AT services and a document upload carry a retry key, so a retry is not saved twice')
_i2own = ('ScheduleView.swift', 'ReferralsView.swift', 'MessagesView.swift', 'DashboardView.swift', 'AccommodationsView.swift', 'ProcurementView.swift',
          'EquipmentView.swift', 'ATServicesView.swift', 'KnowledgeView.swift', 'TrainingView.swift', 'IncidentsView.swift', 'ProgramsView.swift',
          'ContractsView.swift', 'Parity445I2.swift')
static_check(not [f for f in _i2own if '.accessibilityHint(' in _i2[f] or '.navigationDestination(' in _i2[f] or '.quaternary' in _i2[f]],
             '4.45.0 I2: the parity work keeps the Mac navigation, help in labels and tile fills')

# ---- 4.45.0 parity I1 (clients and tracks: what the Android app had and the iPhone and Mac lacked) ----
_i1 = {p.name: p.read_text() for p in (root / 'ios/Sources').glob('*.swift')}
_i1par = _i1['Parity445Clients.swift']
_i1api = (root / 'public/api.php').read_text()
_i1hours = _i1['LogHoursView.swift']
_i1sigs = _i1['SignatureView.swift']
static_check('if let signature { body["signature_b64"] = signature }' in _i1hours
             and 'body["signed_name"] = String(trimmedSignedName.prefix(ClientParity.signedNameLimit))' in _i1hours
             and 'static let signedNameLimit = 120' in _i1par
             and 'static let hoursSignedNameLabel = "Client\'s typed name (optional; counts as their acknowledgement)"' in _i1par
             and 'CaptionedField(label: ClientParity.hoursSignedNameLabel, text: $signedName, errorName: "Client\'s typed name")' in _i1hours
             and 'HoursSignatureSheet(clientName: signerName) { png in signature = png }' in _i1hours
             and _i1hours.count('signature = nil\n') >= 4 and _i1hours.count('signedName = ""') >= 3
             and '.discardChangesGuard(hasChanges: hasUnsaved, busy: busy,' in _i1hours
             and "$input['signature_b64']" in _i1api and "api_text($input, 'signed_name', 120, 'Signed name')" in _i1api,
             '4.45.0 I1: logged hours carry the client\'s drawn signature and typed name (120 characters), cleared once logged or queued, and guarded on close')
_i1sheet = _i1sigs[_i1sigs.index('struct HoursSignatureSheet: View {'):]
static_check('func signatureImageBase64(strokes: [[CGPoint]], padSize: CGSize) -> String?' in _i1sigs
             and 'lock.lockNow()' in _i1sheet and '.onAppear { lock.handOver() }' in _i1sheet and '.onDisappear { lock.endHandOver() }' in _i1sheet
             and '.interactiveDismissDisabled(true)' in _i1sheet and 'MacSheetTitle("Client signature for these hours")' in _i1sheet
             and 'Button("Use this signature")' not in _i1sheet and 'Text("Use this signature")' in _i1sheet
             and '.accessibilityHint(' not in _i1sheet and _i1sheet.count('.controlSize(.largeTarget)') >= 2
             and 'Label("Remove client signature", systemImage: "trash")' in _i1hours and '.destructiveTint()' in _i1hours,
             '4.45.0 I1: the hours signature is drawn with the device handed over, locks the app however it closes, and can be removed from the form')
static_check('static func logHoursField(errors: [String: String], message: String) -> String?' in _i1par
             and all(s in _i1par for s in ('("Goal this session advanced", "Goal this session advanced")', '("RSA category this visit", "RSA category this visit")',
                                           '("Service this visit", "Service this visit")', '("Work date", "Date")'))
             and '?? ClientParity.logHoursField(errors: refusedFields, message: error.localizedDescription)' in _i1hours
             and all('errorName: "%s", selection:' % f in _i1hours for f in ('Service this visit', 'RSA category this visit', 'Goal this session advanced'))
             and '.errorField("Client signature")' in _i1hours,
             '4.45.0 I1: a refused hours entry is tied to its field, the pickers and the work date too')
_i1clients = _i1['ClientsView.swift']
_i1note = between(_i1clients, 'struct AddNoteSheet: View {', '// MARK: - Parity helpers (accessibility profile + AI drafting)')
static_check('static let narrativeEditLabel = "Narrative (optional; left blank keeps the narrative already saved)"' in _i1par
             and '@State private var editNarrative = ""' in _i1note and '@State private var sectionsBefore: [String]?' in _i1note
             and 'private var narrativeText: String { editsStructuredNote ? editNarrative : body_ }' in _i1note
             and 'ParagraphField(editsStructuredNote ? ClientParity.narrativeEditLabel : "Narrative", text: narrativeBinding, lines: 3...12, caption: false)' in _i1note
             and 'if structured && editNote == nil {' not in _i1note
             and 'if !narrativeText.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty {\n                payload["body"] = narrativeText' in _i1note
             and '|| !editNarrative.isEmpty' in _i1note
             and 'Label("Restore my sections", systemImage: "arrow.uturn.backward")' in _i1note and 'announce(ClientParity.sectionsRestored)' in _i1note
             and 'static let sectionsRestored = "Your sections are back."' in _i1par
             and 'let r: NoteUpdateReply = try await api.call("update_note", body: payload' in _i1note
             and 'if r.unchanged { updated = ClientParity.nothingChanged }' in _i1note
             and 'static let nothingChanged = "Nothing changed, so the note was not saved again."' in _i1par
             and 'if let typedNarrative { body_ = typedNarrative; editNarrative = "" }' in _i1note
             and "'unchanged' => true" in _i1api,
             '4.45.0 I1: a structured note being edited has its Narrative box and Format with AI, "Restore my sections", and says when nothing changed')
_i1sign = _i1['DocumentsToSign.swift']
_i1off = _i1['OfflineSigning.swift']
static_check('static func expired(clientId: Int, owner: Int) -> [PreparedSignature]' in _i1off and 'var isExpired: Bool { expiresAt <= Date() }' in _i1off
             and 'stored(owner: owner).filter { !$0.isExpired }' in _i1off and 'let current = stored.items.filter { $0.expiresAt > now }' not in _i1off
             and 'HeadedSection("Prepared here, now out of time")' in _i1sign and 'ScopedForEach("expired", expiredPrepared)' in _i1sign
             and 'static let preparedExpired = "Prepared more than two days ago, so it can no longer be signed. Prepare it again."' in _i1par
             and 'Label(sendingNow ? "Sending…" : "Send now", systemImage: "arrow.up.circle")' in _i1sign and 'await api.flushQueue()' in between(_i1sign, 'private func sendNow() async {', '\n    }\n')
             and 'static let sendNowAllSent = "Sent. The server has every signature taken here."' in _i1par
             and 'try api.discardQueued(item.id)' in _i1sign and 'removingWaiting.map { Platform.onDevice("Remove the signature for \\($0.title) from this phone?' in _i1sign
             and 'Platform.onDevice("Keep \\(row.title) on this phone to sign with no signal")' in _i1sign
             and 'PreparedSignature(document: r.signature, clientId: clientId, clientName: client.name, started: row.sentAt)' in _i1sign
             and '.accessibilityElement(children: .combine)' not in between(_i1sign, 'HeadedSection("Signed here, waiting to send")', 'HeadedSection("Send or sign")'),
             '4.45.0 I1: Documents to sign has Send now, Remove for a refused signature, keeps a waiting document on the device, and lists expired ones with the reason')
_i1stop = between(_i1sign, '    private func stopWithoutSigning() {', '    private func sign() async {')
static_check('} catch {}' not in _i1stop and all('onNotice(ClientParity.%s(title))' % f in _i1stop
                                                 for f in ('withdrawnUnsigned', 'signedNotWithdrawn', 'alreadyWithdrawn', 'couldNotWithdraw'))
             and 'was not signed and could not be withdrawn, so it is still waiting to be signed here.' in _i1par,
             '4.45.0 I1: stopping without signing always says what became of the request, a failed withdrawal too')
_i1edit = _i1['ClientEditSheet.swift']
static_check('static let counselorConfirmLabel = "I confirmed this email address with the counselor"' in _i1par
             and 'Toggle(ClientParity.counselorConfirmLabel, isOn: $confirmCounselor)' in _i1edit
             and 'if offersCounselorConfirmation && confirmCounselor { body["counselor_verified"] = true }' in _i1edit
             and 'return verified == false || now != (stored ?? "").trimmingCharacters(in: .whitespacesAndNewlines)' in _i1par
             and 'counselorVerified = client.flatMap { SessionNoteTarget.flag($0, .counselorVerified) }' in _i1clients
             and 'counselorVerified: counselorVerified, texting:' in _i1clients
             and "!empty($input['counselor_verified']) ? 1" in _i1api and "$client['counselor_verified'] = (bool)$client['counselor_verified'];" in _i1api,
             '4.45.0 I1: the client form confirms the counselor\'s email address (counselor_verified), offered for an unconfirmed or changed address')
static_check('CaptionedField(label: "Say why", text: $closureSayWhy, errorName: "Say why")' in _i1edit
             and 'body["closure_note"] = closureReason == "Other" && !sayWhy.isEmpty ? sayWhy : statusNote' in _i1edit
             and 'if existing == nil && !api.scoped && selfAssigned == 0 && assignedTo == 0 && api.userId > 0 {' in _i1edit
             and 'if existing == nil && selfAssigned > 0 && opened.count > 10 { opened[10] = String(selfAssigned) }' in _i1edit
             and 'confirmCounselor || !closureSayWhy.isEmpty ||' in _i1edit,
             '4.45.0 I1: closing for the reason Other has "Say why", and a new client starts assigned to the person adding it without counting as a change')
static_check('if let phone = client.phone?.trimmingCharacters(in: .whitespaces), !phone.isEmpty {' in _i1clients
             and 'ClientParity.ipeDateText(date: d, amendedOn: c.ipeAmendedOn)' in _i1clients
             and 'if detail.extras.preferredLanguage == "es" { LabeledContent("Preferred language", value: "Spanish") }' in _i1clients
             and 'ClientParity.trackRowLine(authNumber: track.authNumber, status: track.status, expiration: track.expirationDate)' in _i1clients
             and 'parts.append("ends \\(formatDate(ends))")' in _i1par
             and 'OpenRow(value: ClientRoute.messages) {' in _i1clients and 'case .messages: MessageThreadView(clientId: clientId, clientName: detail.client.name)' in _i1clients
             and 'OpenRow(value: ClientRoute.briefing) { Label("AI case briefing"' in _i1clients
             and 'case .briefing: ClientBriefingView(clientId: clientId, clientName: detail.client.name)' in _i1clients
             and 'static func offersBriefing(_ api: API) -> Bool { api.can("clients") && api.aiHas("briefing") }' in _i1par,
             '4.45.0 I1: the client list shows the phone; the record shows the IPE amendment, Spanish, each track\'s end date, Message and the AI case briefing')
_i1brief = between(_i1par, 'struct ClientBriefingView: View {', '\n}\n')
static_check('try await api.call("workflow_briefing", body: ["client_id": clientId, "adapt": adapt])' in _i1brief
             and 'Toggle("Suggest homework adaptations", isOn: $adapt)' in _i1brief
             and 'AI output is a draft. Verify each claim using the linked records. Nothing is saved or assigned by generating a briefing.' in _i1brief
             and 'older or lower-priority records were left out to fit, so the evidence is incomplete.' in _i1brief
             and 'api.copyProtected(text)' in _i1brief and 'ScopedForEach("brief", list)' in _i1brief and 'HeadedSection("\\(title) (\\(list.count))")' in _i1brief
             and 'MacCommand("Generate Briefing", enabled: !busy)' in _i1brief and '.textSelection(' not in _i1brief
             and '.navigationDestination(' not in _i1par and '.accessibilityHint(' not in _i1par and 'NavigationLink' not in _i1par,
             '4.45.0 I1: the record\'s AI case briefing is for that client, a draft with its sources, said once, with protected copies')
_i1docs = _i1['DocumentsAndHomework.swift']
_i1after = between(_i1clients, 'struct AfterClosureSection: View {', 'struct PhoneSurveySheet: View {')
static_check('if sharing && api.can("clients") {' in _i1docs and 'if document.canDelete && api.can("clients") {' in _i1docs
             and _i1docs.count('if api.can("clients") {') >= 2 and '.isEmpty && api.can("clients") {' in _i1docs
             and 'if api.can("clients") {\n                    Button { confirmation = nil; showingUpload = true }' in _i1clients
             and 'commands.append(MacCommand("Upload Document", key: "u")' in _i1clients
             and 'if r.canWithdraw && api.can("clients") {' in _i1clients and 'api.serverAtLeast(4, 37) && api.can("clients") {' in _i1clients
             and 'if api.can("clients") {\n                            Picker("Privacy notice given", selection: $privacyHow) {' in _i1clients
             and _i1after.count('if api.can("clients") {') == 2
             and 'if api.can("clients") {\n                Button { showAdd() } label: { Label("Record a tech assessment"' in _i1edit,
             '4.45.0 I1: upload, sharing, the trash, homework edits, tech assessments, the after-closure actions, releases, the portal link and the privacy notice need the clients permission')
_i1track = _i1['TrackDetailView.swift']
_i1send = between(_i1track, 'struct SendReportSheet: View {', '/// report_form\'s reply (4.34.0).')
static_check('hint: form.counselorVerified == false ? ClientParity.counselorUnconfirmed : nil, errorName: "Send to")' in _i1send
             and 'static let counselorUnconfirmed = "The counselor\'s email address has not been confirmed yet. Check it before sending."' in _i1par
             and 'ClientParity.reportSentMessage(subject: result.reportSubject, sentTo: result.sentTo' in _i1send
             and 'let what = named.isEmpty ? "The report" : "“\\(named)”"' in _i1par
             and 'showFormError(refusal, in: &self.error, field: ClientParity.reportField(refusal))' in _i1send
             and 'if message.contains("to sign the report") { return "Signature" }' in _i1par
             and "'report_subject' => (string)$report['subject']" in _i1api,
             '4.45.0 I1: the emailed report warns of an unconfirmed counselor address, is confirmed by its subject, and ties a refusal to the signature or the recipient')
static_check('ClientParity.runOutLine(date: runOut?.runOut, basis: runOut?.runOutBasis)' in _i1track
             and 'if let reply: TrackRunOut = try? await api.call("amendment", query: ["track": String(track.id)]) { runOut = reply }' in _i1track
             and 'run out around \\(formatDate(date))."' in _i1par
             and 'Text("By \\(author)")' in _i1track and '", by \\(note.author!)"' in _i1track
             and 'let r: GoalHistoryReply = try await api.call("goal_progress", query: ["goal": String(goalId)])' in _i1track
             and 'ClientParity.historyCutLine(shown: history.count, total: total)' in _i1track
             and 'return "Showing the latest \\(shown) of \\(total) entries. The older ones are on the website."' in _i1par
             and all('"%s"' % k in between(_i1track, 'private static let errorOrder = [', ']') for k in ('service_type', 'bundle_id', 'rsa_category', 'status', 'report_cadence', 'amendment_reason'))
             and all('errorName: "%s", selection:' % f in _i1track for f in ('Service type', 'Service bundle', 'Single RSA service category', 'Status', 'Automatic progress reports')),
             '4.45.0 I1: a track shows its projected run-out and each note\'s author, a goal\'s history says "latest N of M", and every track field takes its error')
_i1own = ('ClientsView.swift', 'ClientEditSheet.swift', 'TrackDetailView.swift', 'LogHoursView.swift', 'DocumentsToSign.swift', 'OfflineSigning.swift',
          'DocumentsAndHomework.swift', 'SignatureView.swift', 'Parity445Clients.swift')
static_check(not [f for f in _i1own if '.accessibilityHint(' in _i1[f] or '.navigationDestination(' in _i1[f]],
             '4.45.0 I1: the parity work keeps the Mac navigation and help in labels')

# ---------------------------------------------------------------------------------------------
# 4.45.0 parity I3 (platform and Mac): the Mac's Text size, the text colours set where a bar
# cannot inherit them, one offline rule on every device, the voice assistant's sections, the
# versions on Account, website pages inside the Mac app, and the Mac's windows out of screenshots.
_i3 = {p.name: p.read_text() for p in sorted((root / 'ios/Sources').glob('*.swift'))}
_i3mac = {p.name: p.read_text() for p in sorted((root / 'ios/Mac').glob('*.swift'))}
_i3size = _i3mac['MacTextSize.swift']
static_check('case standard = 0, large, larger, veryLarge, largest' in _i3size
             and all(s in _i3size for s in ('"Large, 115 percent"', '"Larger, 130 percent"', '"Very large, 150 percent"', '"Largest, 175 percent"'))
             and 'static let current' in _i3size
             and 'method_exchangeImplementations(original, scaled)' in _i3size and '#selector(NSFont.systemFontSize(for:))' in _i3size
             and 'MacTextSize.install()' in between(_i3['CaseManagementApp.swift'], '    init() {', '\n    }\n')
             and '.macTextSize()' in _i3mac['MacApp.swift'] and _i3mac['MacAppLock.swift'].count('.macTextSize()') == 2
             and '.labeledContentStyle(MacScaledLabeledContent())' in _i3size and '.toggleStyle(MacScaledToggle())' in _i3size
             and 'MacToolbarSearch.keepSystemSize()' in _i3size,
             '4.45.0 I3: the Mac has five text sizes, read once at launch, that scale text, controls, rows and the names beside controls (the toolbar\'s search field stays the system\'s)')
_i3setting = between(_i3size, 'struct MacTextSizeSetting: View {', '\n}\n')
static_check('.helpInLabel("Takes effect when the app next opens.", label: "Text size")' in _i3setting
             and 'announce(' not in between(_i3setting, 'Picker("Text size", selection: $chosen)', 'Text(changed')
             and 'if recorder.isActive {' in _i3setting and 'if unsaved.hasAny {' in _i3setting and 'if !nothingTyped {' in _i3setting
             and 'Button("Quit and reopen now")' in between(_i3setting, '            } else {', '            if failed {')
             and 'MacTextSizeSetting(nothingTyped:' in _i3['AccountView.swift']
             and 'var hasAny: Bool { !items.isEmpty }' in _i3['MacNavigation.swift']
             and '.accessibilityHint(' not in _i3size,
             '4.45.0 I3: a new text size waits for the next launch and says so; Quit and reopen is offered only while nothing typed, unsaved or being recorded could be lost')
static_check('static var largeTarget: ControlSize' in _i3['AccessibilityHelpers.swift']
             and '.controlSize(.large)' not in _i3['AccountView.swift'] and '.controlSize(.large)' not in _i3['VoiceAssistant.swift']
             and '.controlSize(.large)' not in _i3['CaseManagementApp.swift'],
             '4.45.0 I3: the large buttons of Account, the assistant and the lock follow the Mac\'s text size (ControlSize.largeTarget)')

# Text colours: nothing on the iPhone's root (a bar handed any first level drew its icons black in
# the dark appearance); the three levels inside LabeledContent, Form and ProgressView instead.
_i3fg = between(_i3['AccessibilityHelpers.swift'], 'struct AppForeground: ViewModifier {', '\n#endif\n')
static_check('.foregroundStyle(.primary, Color.secondaryText)' not in _i3['CaseManagementApp.swift']
             and '.foregroundStyle(.primary, Color.secondaryText)' not in _i3mac['MacApp.swift']
             and '.appForeground()' in _i3['CaseManagementApp.swift'] and '.appForeground()' in _i3mac['MacApp.swift']
             and '.appForeground()' in _i3mac['MacAppLock.swift']
             and 'fileprivate func textLevels() -> some View { foregroundStyle(.primary, Color.secondaryText, .tertiary) }' in _i3['AccessibilityHelpers.swift']
             and all(s in _i3fg for s in ('.labeledContentStyle(SecondaryTextLabeledContent())', '.formStyle(SecondaryTextForm())', '.progressViewStyle(SecondaryTextProgress())'))
             and '#if os(macOS)\n        content.textLevels()\n        #else' in _i3fg
             and all(s in _i3fg for s in ('LabeledContent(configuration).labeledContentStyle(.automatic).textLevels()',
                                          'Form(configuration).formStyle(.automatic).textLevels()',
                                          'ProgressView(configuration).progressViewStyle(.automatic).textLevels()')),
             '4.45.0 I3: the iPhone\'s bars are handed no text colour (their icons were black on the dark bar); secondary text keeps its 7:1 colour inside values, forms and progress; the Mac names a third level')

# One offline rule on every device: 30 client records, 14 days, refused at read time.
_i3cache = _i3['OfflineCache.swift']
_i3kt = (root / 'android/app/src/main/java/org/casemanagement/app/CachePolicy.kt').read_text()
static_check('const val MAX_CLIENTS = 30' in _i3kt and 'const val MAX_AGE_MS = 14L * 24 * 60 * 60 * 1000' in _i3kt
             and 'static let maxClients = 30' in _i3cache and 'static let maxAge: TimeInterval = 14 * 24 * 3600' in _i3cache
             and '!CachePolicy.usable(savedAt: savedAt)' in between(_i3cache, 'static func load(key: String, owner: Int)', '\n    }\n')
             and '30 * 24 * 3600' not in _i3cache
             and 'if CachePolicy.isClientRecord(key) { trim(owner: owner, checkAge: false) }' in between(_i3cache, 'static func save(_ data: Data, key: String, owner: Int) {', '\n    }\n')
             and 'OfflineCache.trimAll()' in between(_i3['CaseManagementApp.swift'], '    init() {', '\n    }\n')
             and 'Text(CachePolicy.statement)' in _i3['AccountView.swift']
             and '\\(maxClients) client records' in _i3cache and '14 days old' in _i3cache
             and 'static let ownExpiry: Set<String> = ["prepared-signatures"]' in _i3cache
             and 'private static let key = "prepared-signatures"' in _i3['OfflineSigning.swift']
             and '30 days' not in _i3['DashboardView.swift'],
             '4.45.0 I3: iPhone and Mac keep at most 30 client records and nothing past 14 days, as Android; an older copy is refused when read; Account says the rule; documents prepared for signing keep their own time limit')
with tempfile.TemporaryDirectory(prefix='cms-445-i3-') as _i3tmp:
    (Path(_i3tmp) / 'main.swift').write_text(
        'import Foundation\nfunc check(_ ok: Bool, _ label: String) { if !ok { print("FAIL: " + label); exit(1) }; print("PASS: " + label) }\n'
        + between(_i3cache, 'enum CachePolicy {', '\n}\n')
        + '''
let now = Date(timeIntervalSince1970: 1_800_000_000)
func ago(_ days: Double) -> Date { now.addingTimeInterval(-days * 86400) }
check(CachePolicy.isClientRecord("client-12") && !CachePolicy.isClientRecord("clients-who-me") && !CachePolicy.isClientRecord("client-") && !CachePolicy.isClientRecord("client-1a"), "only client-<id> is a client record")
check(CachePolicy.usable(savedAt: ago(13.9), now: now) && !CachePolicy.usable(savedAt: ago(14.1), now: now), "14 days, not a day more")
check(CachePolicy.usable(savedAt: ago(-0.5), now: now) && !CachePolicy.usable(savedAt: ago(-2), now: now), "a copy dated more than a day ahead is refused")
var saved: [String: Date] = [:]
for i in 1...31 { saved["client-\\(i)"] = ago(Double(i) / 10) }
saved["schedule"] = ago(1); saved["followups"] = ago(15); saved["prepared-signatures"] = ago(20); saved["client-99"] = ago(15)
let drop = CachePolicy.toDrop(saved: saved, now: now)
check(drop == ["client-31", "client-99", "followups"], "the 30 client records opened most recently stay; what is past 14 days goes; prepared documents keep their own limit")
let afterSave = CachePolicy.toDrop(saved: saved, now: now, checkAge: false)
check(afterSave == ["client-31", "client-99"], "after a save only the number of client records is held to 30 (the oldest go)")
''')
    subprocess.run(['swiftc', '-module-cache-path', str(Path(_i3tmp) / 'm'), str(Path(_i3tmp) / 'main.swift'), '-o', str(Path(_i3tmp) / 't')], check=True)
    _i3run = subprocess.run([str(Path(_i3tmp) / 't')], capture_output=True, text=True)
    print(_i3run.stdout, end='')
    static_check(_i3run.returncode == 0, '4.45.0 I3: the offline rule keeps 30 client records and 14 days (run)')

# The voice assistant's "open …": every section the Android app opens, each under its own permission.
_i3voice = _i3['VoiceAssistant.swift']
_i3from = between(_i3voice, 'static func from(_ section: String) -> VoiceSection? {', '\n    }\n')
_i3routes = between((root / 'android/app/src/main/java/org/casemanagement/app/ui/VoiceScreen.kt').read_text(), 'private val SECTION_ROUTES = mapOf(', '\n)')
_i3names = re.findall(r'"([^"]+)" to "', _i3routes)
_i3route = between(_i3['CaseManagementApp.swift'], 'enum DashboardRoute: Hashable {', '\n    }\n\n    /// A sheet a Siri shortcut')
static_check(len(_i3names) >= 27 and not [n for n in _i3names if '"%s"' % n not in _i3from]
             and '@MainActor func allowed(_ api: API) -> Bool {' in _i3route
             and 'case .waitlist: return api.can("referrals")' in _i3route and 'case .utilization: return api.can("analytics")' in _i3route
             and 'case .contracts, .invoices: return api.can("billing")' in _i3route
             and 'guard route.allowed(api) else { return }' in _i3['CaseManagementApp.swift']
             and 'if let screen = VoiceSection.from(section), let api, !screen.allowed(api) {' in _i3voice
             and 'case .pipeline: self = .intakeProgress' in _i3mac['MacApp.swift'],
             '4.45.0 I3: the assistant opens every section the Android app opens, each under the permission its own screen asks for, and does not offer one the account may not open')
# The Mac has the voice assistant, the widget and the Siri shortcuts after all (the "4.45.0
# leftovers" block at the end checks each); nothing still says it has not.
_i3proj = (root / 'ios/project.yml').read_text()
static_check('if key == "voice" { return false }' not in _i3['API.swift']
             and '          - AppIntents.swift\n          - WidgetShared.swift' not in _i3proj
             and 'on the iPhone only' not in (root / 'MAC-APP.md').read_text()
             and 'The voice assistant is not in the Mac app' not in _i3['AccountView.swift'],
             '4.45.0 I3: no note still says the Mac app has no voice assistant, widget or Siri shortcuts')

# Account: the server and the versions; on the Mac the guide and the policy open inside the app.
_i3acct = _i3['AccountView.swift']
_i3about = between(_i3acct, 'private var aboutSection: some View {', '\n    }\n')
static_check('LabeledContent("Server", value: API.base.host ?? API.base.absoluteString)' in _i3about
             and 'LabeledContent("App version", value: Self.appVersionText)' in _i3about
             and 'LabeledContent("Website version", value: website)' in _i3about
             and '            helpSection\n            aboutSection\n' in _i3acct
             and 'NavigationLink { AvailabilityView() } label: { Text("My availability") }' in _i3acct
             and 'MacActions.shared.request(.section(.userGuide))' in between(_i3acct, 'private var helpSection: some View {', '\n    }\n')
             and 'MacActions.shared.request(.section(.privacyPolicy))' in between(_i3acct, 'private var helpSection: some View {', '\n    }\n'),
             '4.45.0 I3: Account shows the server, the app version and the website version; My availability, the user guide and the privacy policy are reached from it')
_i3web = _i3mac['MacWebView.swift']
static_check('WKWebsiteDataStore.nonPersistent()' in _i3web and 'if userId != owner {' in _i3web
             and 'private func isOwnPage(_ url: URL) -> Bool { url.scheme == "https" && url.host == home.host }' in _i3web
             and 'if navigationAction.navigationType == .linkActivated { NSWorkspace.shared.open(url) }' in _i3web
             and all(s in _i3web for s in ('Button("Back in the page")', 'Button("Reload")', 'Button("Open in your browser")',
                                           'MacCommand("Back in the Page"', 'MacCommand("Reload the Page")', 'MacCommand("Open the Page in Your Browser")'))
             and 'Text(title).font(.title2.bold()).accessibilityAddTraits(.isHeader)' in _i3web
             and 'web.pageZoom = MacTextSize.current.scale' in _i3web
             and 'struct MacWebPageView' not in _i3mac['MacApp.swift']
             and 'if canSwitch { MacActions.shared.request(.section(section)) }' in _i3mac['MacApp.swift']
             and '.accessibilityHint(' not in _i3web,
             '4.45.0 I3: the user guide and the privacy policy are shown inside the Mac app (the website\'s own pages only, sign-in kept in memory), with a heading, Back, Reload and Open in your browser as buttons and in the Actions menu')

# The Mac's windows are left out of screenshots and screen sharing once turned on on that Mac.
_i3cap = _i3mac['MacCaptureProtection.swift']
static_check('let wanted: NSWindow.SharingType = on ? .none : .readOnly' in _i3cap
             and 'for window in app.windows where window.sharingType != wanted { window.sharingType = wanted }' in _i3cap
             and 'static var on: Bool { UserDefaults.standard.bool(forKey: key) }' in _i3cap and 'private var hidden = false' in _i3cap
             and 'MacCaptureProtection.install()' in between(_i3['CaseManagementApp.swift'], '    init() {', '\n    }\n')
             and 'Toggle("Keep this app out of screenshots and screen sharing", isOn: $hidden)' in _i3cap
             and 'MacCaptureSetting()' in _i3acct
             and 'This is a request to macOS, not a guarantee' in (root / 'MAC-APP.md').read_text()
             and 'iOS lets no app block a screenshot' in (root / 'MAC-APP.md').read_text()
             and '.accessibilityHint(' not in _i3cap,
             '4.45.0 I3: the Mac app asks macOS to leave its windows out of screenshots and screen sharing (off until turned on with a switch on that Mac), and the guide says what that cannot do')

# 4.45.0 leftovers: the Mac gets the voice assistant, the widget and the Shortcuts actions; large
# buttons follow the Mac's Text size; record links open in the Mac window; the iPhone can cover
# its screens while the screen is recorded or mirrored; assessor names. Static.
_lo = {p.name: p.read_text() for p in sorted((root / 'ios/Sources').glob('*.swift'))}
_lomac = {p.name: p.read_text() for p in sorted((root / 'ios/Mac').glob('*.swift'))}
_loproj = (root / 'ios/project.yml').read_text()
_lodoc = (root / 'MAC-APP.md').read_text()
_lovoice = _lo['VoiceAssistant.swift']
# 1. The voice assistant on the Mac.
_loended = swift_func(_lovoice, 'private func announcementEnded(_ id: UUID, timedOut: Bool = false) {')
static_check('#if os(macOS)' not in between(_lo['API.swift'], 'func aiHas(_ key: String) -> Bool {', '\n    }')
             and 'if pendingConfirm != nil || timedOut {' in _loended and 'if phase == .speaking { afterSpeaking() }\n        #else' in _loended
             and 'let tooLong = estimate > Self.readerWaitLimit' in _lovoice
             and 'if self.announcing == id { self.announcementEnded(id, timedOut: tooLong) }' in _lovoice
             and 'if pendingConfirm != nil, repliesViaVoiceOver, !said.contains("Choose ") {' in _lovoice
             and 'if recognizer.supportsOnDeviceRecognition { req.requiresOnDeviceRecognition = true }' in _lovoice,
             '4.45.0 leftovers: the assistant is offered on the Mac; a reply read by macOS VoiceOver ends after an estimated wait (as Android), a question or a reply too long for it never opens the microphone, and the recogniser settings are the iPhone\'s')
_lovoicemenu = between(_lomac['MacApp.swift'], 'if voiceOffered {\n                if !screenCommands.isEmpty { Divider() }', 'Button("Stop the Voice Assistant")')
static_check('if ctrl.phase == .speaking || (Platform.isMac && ctrl.phase != .idle) {' in _lovoice
             and '.onMac { $0.accessibilityLabel("Stop, Command-Shift-S") }' in _lovoice
             and 'MacCommand("Voice Assistant") { showingVoice = true }' in _lo['DashboardView.swift']
             and 'MacCommand("Voice Assistant", enabled: detail != nil) { showingVoice = true }' in _lo['ClientsView.swift']
             and 'MacCommand("Voice Assistant", enabled: trackClientId != nil) { showingVoice = true }' in _lo['TrackDetailView.swift']
             and 'private var screenCommands: [MacCommand] { screen.front.filter { $0.title != MacVoice.commandTitle } }' in _lomac['MacApp.swift']
             and 'if let own = screenVoice { own.action() } else { MacActions.shared.request(.voice) }' in _lovoicemenu
             and _lovoicemenu.count('.keyboardShortcut("m", modifiers: [.command, .shift])') == 2
             and 'Button(micTitle) { voice.runMic() }' in _lovoicemenu and '.disabled(!ready || !voice.micEnabled || !voice.inFront(sheets: back.sheetDepth))' in _lovoicemenu
             and 'Button("Stop the Voice Assistant") { voice.runStop() }\n                    .keyboardShortcut("s", modifiers: [.command, .shift])\n                    .disabled(!ready || !voice.busy)' in _lomac['MacApp.swift']
             and 'MacVoice.shared.set(id, micTitle: "Voice Assistant: \\(micLabel)", micEnabled: ctrl.phase != .thinking, busy: ctrl.phase != .idle,' in _lovoice
             and '.onDisappear { MacVoice.shared.clear(id) }' in _lovoice
             and '.onReceive(lock.$locked) { locked in\n                if locked { ctrl.stopTapped() }' in _lovoice
             and '.sheet(isPresented: $showingVoice) { VoiceView() }' in _lomac['MacApp.swift']
             and 'MacActions.shared.request(.voice)' in _lo['CaseManagementApp.swift'],
             '4.45.0 leftovers: on the Mac the Actions menu opens the assistant from every screen (Command-Shift-M; with the client or track where one is shown), is its microphone button while it is open, and stops it (Command-Shift-S) whenever it is busy; it stops when the app locks')
_loacct = _lo['AccountView.swift']
_lodevice = between(_loacct, 'private var deviceSection: some View {', 'LabeledContent("Offline entries"')
static_check(re.search(r'#if os\(iOS\)\s*Picker\("Voice assistant: pause before sending"', _lodevice) is None
             and all(t in _lodevice for t in ('Picker("Voice assistant: pause before sending"', 'Toggle("Voice assistant: read replies with VoiceOver"',
                                              'Toggle("Voice assistant: start listening when opened"', 'Text(Platform.pointerWords("Until I tap the microphone")).tag(0.0)'))
             and '.accessibilityHint(' not in _lodevice
             and 'Voice assistant (from 4.45.0).' in _lodoc and 'Command-Shift-M' in _lodoc and 'about 12 characters a second' in _lodoc,
             '4.45.0 leftovers: the assistant\'s listening options are in Account settings on the Mac too, and the guide says how the Mac assistant listens, stops and waits for VoiceOver')
# 2. The Mac widget and the Shortcuts actions.
_lowidget_target = between(_loproj, '\n  CaseManagementMacWidget:\n', '\n  # Accessibility audits')
_lomac_target = between(_loproj, '\n  CaseManagementMac:\n    type: application', '\n  # Home-screen widget')
_loshared = _lo['WidgetShared.swift']
static_check('excludes:' not in _lomac_target and '- target: CaseManagementMacWidget' in _lomac_target
             and 'com.apple.security.application-groups: [$(TeamIdentifierPrefix)$(CMS_MAC_BUNDLE_ID)]' in _lomac_target
             and all(t in _lowidget_target for t in ('type: app-extension', 'platform: macOS', 'com.apple.security.app-sandbox: true',
                     'com.apple.security.application-groups: [$(TeamIdentifierPrefix)$(CMS_MAC_BUNDLE_ID)]', 'ENABLE_HARDENED_RUNTIME: YES',
                     'PRODUCT_BUNDLE_IDENTIFIER: $(CMS_MAC_BUNDLE_ID).widget', 'NSExtensionPointIdentifier: com.apple.widgetkit-extension',
                     'path: Widget/CaseManagementWidget.swift', 'path: Sources/WidgetShared.swift'))
             and re.search(r'^\s+(MARKETING_VERSION|CURRENT_PROJECT_VERSION):', _lowidget_target, re.M) is None
             and 'groups: [macVersion]' in _lowidget_target and 'CFBundleShortVersionString: $(MARKETING_VERSION)' in _lowidget_target
             and 'CFBundleVersion: $(CURRENT_PROJECT_VERSION)' in _lowidget_target and 'PlistBuddy' not in _lowidget_target
             and not re.search(r'application-groups: \[[A-Z0-9]{10}\.', _loproj),
             '4.45.0 leftovers: the Mac app embeds a sandboxed widget with hardened runtime; the two share a container named after the signing team (never written in the project), and the widget takes the Mac app\'s version')
_lorel = (root / 'ios/mac-release.sh').read_text()
static_check('WIDGET="$APP/Contents/PlugIns/CaseManagementMacWidget.appex"' in _lorel
             and _lorel.index('WIDGET="$APP/Contents/PlugIns') < _lorel.index('xcrun notarytool submit')
             and 'grep "^Authority=Developer ID Application"' in between(_lorel, 'WIDGET_SIGNATURE=', 'WIDGET_ENTITLEMENTS=')
             and 'grep "flags=.*runtime"' in _lorel and 'grep "com.apple.security.app-sandbox"' in _lorel
             and 'codesign --verify --deep --strict "$APP"' in _lorel,
             '4.45.0 leftovers: the release script checks the widget inside the app (Developer ID, hardened runtime, sandbox) before it sends the app to be notarized')
static_check('SecTaskCopyValueForEntitlement(task, "com.apple.security.application-groups" as CFString, nil)' in _loshared
             and 'guard let id = Bundle.main.bundleIdentifier, !id.hasSuffix(".widget"),' in _loshared
             and '#if os(iOS)' not in swift_func(_lo['ScheduleView.swift'], 'private func writeTodaySnapshot() {')
             and re.search(r'#endif\n\s*// Another account\'s day is not this one\'s[^\n]*\n\s*TodaySnapshot\.clear\(\)', _lo['CaseManagementApp.swift'])
             and 'client' not in between(_loshared, 'struct Entry: Codable {', '}').lower()
             and _lo['AppIntents.swift'].count(': AppIntent {') == 4 and '#if os(iOS)\nstruct' not in _lo['AppIntents.swift']
             and 'layout.containerBackground(Color(nsColor: .textBackgroundColor), for: .widget)' in (root / 'ios/Widget/CaseManagementWidget.swift').read_text()
             and 'Widget and Shortcuts (from 4.45.0).' in _lodoc,
             '4.45.0 leftovers: the Mac saves the day summary (times and check-ins, never a name) for its widget and the same four Shortcuts actions, and clears it at sign-out and when the account changes')
# 3. Large buttons follow the Mac's Text size.
_loplain = [n for n, t in {**_lo, **_lomac}.items() if re.search(r'\.controlSize\(\.large\)(?!Target)', re.sub(r'//[^\n]*', '', t))]
static_check(not _loplain and sum(t.count('.controlSize(.largeTarget)') for t in _lo.values()) >= 45,
             '4.45.0 leftovers: every button a screen wants large follows the Mac\'s Text size (ControlSize.largeTarget; none left at plain large: %s)' % ', '.join(_loplain))
# 4. Record links open inside the Mac window.
_loopen = swift_func(_lo['PlatformCompat.swift'], '@MainActor static func openInBrowserOnMac(_ url: URL, always: Bool = false) -> Bool {')
_losheet = _lomac['MacWebView.swift'][_lomac['MacWebView.swift'].index('struct MacWebSheet: View {'):]
static_check('if !always, url.scheme == "https", url.host == API.base.host { return false }' in _loopen
             and 'MacWebSheet(url: url, userId: api.userId, onDone: onDone)' in _lo['DashboardView.swift']
             and 'NSWorkspace.shared.open(url); onDone()' not in _lo['DashboardView.swift']
             and all(t in _losheet for t in ('Button("Back in the page")', 'Button("Reload")', 'Button("Open in your browser")',
                                             'Button("Done") { onDone() }.keyboardShortcut(.cancelAction)', 'MacSheetTitle(title)'))
             and '.accessibilityHint(' not in _losheet
             and 'Platform.openInBrowserOnMac(siteURL(path), always: true)' in _loacct
             and 'still open in your browser, because a passkey can only be added there' in _lodoc,
             '4.45.0 leftovers: a record link in the Dashboard, the Action center, the briefing or Alerts opens the website\'s own page in a sheet of the Mac window (Back, Reload, Open in your browser, Done); Account\'s links stay in the browser')
# 5. The iPhone's screens covered while the screen is recorded or mirrored.
_locover = _lo['CaptureCover.swift']
static_check(_locover.startswith('#if os(iOS)') and 'static var on: Bool { UserDefaults.standard.bool(forKey: key) }' in _locover
             and '@AppStorage(CaptureCover.key) private var cover = false' in _locover
             and 'let wanted = Self.on && scene.screen.isCaptured' in _locover and 'UIScreen.capturedDidChangeNotification' in _locover
             and 'window.isUserInteractionEnabled = !voiceOver' in _locover and '.accessibilityHidden(voiceOver)' in _locover
             and 'override var canBecomeKey: Bool { false }' in _locover and '.accessibilityHint(' not in _locover
             and 'a person helping you by watching your mirrored or shared screen could not see this app' in _locover
             and 'iOS lets no app block a screenshot' in _locover
             and 'CaptureCover.shared.install()' in between(_lo['CaseManagementApp.swift'], '    init() {', '\n    }\n')
             and 'CaptureCoverSetting()' in _loacct
             and 'AVAudioSession' not in _locover and 'SessionRecorder' not in _locover
             and 'Cover the app while the screen is recorded or mirrored' in _lodoc and 'A screenshot still shows the screen' in _lodoc,
             '4.45.0 leftovers: the iPhone covers its screens while the screen is recorded or mirrored once turned on (off to start with, and said why); VoiceOver still reads the app, recording is untouched, and the guide says a screenshot cannot be blocked')
# 6. Assessor names, as the Android app.
static_check('let by: String = r.assessor.flatMap { $0.isEmpty ? nil : ", by \\($0)" } ?? ""' in _lo['ScoredAssessmentsView.swift']
             and 'LabeledContent("Given by", value: assessor)' in _lo['ScoredAssessmentsView.swift'],
             '4.45.0 leftovers: a scored assessment says who gave it, in the list and on its own screen')
static_check('System Settings › Privacy & Security › Speech Recognition' in _lovoice and 'System Settings › Privacy & Security › Microphone' in _lovoice
             and 'let list = ctrl.speechDenied ? "Privacy_SpeechRecognition" : "Privacy_Microphone"' in _lovoice
             and 'Label(Platform.isMac ? "Open System Settings" : "Open Settings", systemImage: "gear")' in _lovoice
             and 'Open System Settings button goes to that list' in (root / 'MAC-APP.md').read_text(),
             '4.45.0 leftovers: on the Mac a refused microphone or speech recognition is said with where to turn it on in System Settings, and the button opens that list')
static_check(_lomac['MacWebView.swift'].count('.buttonStyle(.bordered)\n        .controlSize(.largeTarget)') + _lomac['MacWebView.swift'].count('.buttonStyle(.bordered)\n                .controlSize(.largeTarget)') == 2,
             '4.45.0 leftovers: the buttons above a website page in the Mac window follow the Text size (44 points at the larger steps)')
static_check('extension PrivacyIncidentChoices {\n    var today: Date? { todayText.flatMap { APIDate.strictDay($0) } }' in _lo['IncidentsView.swift'],
             '4.45.0 leftovers: the incident choices keep their date helper outside the Decodable (tests/ios_models.py builds it alone)')


# ---------------------------------------------------------------------------------------------
# 4.45.0 administration: everything the website's administrator pages change, in the iPhone and
# Mac apps (the owner: "allow for all settings to be adjusted on the phone including updating").
# The screens are drawn from the server's own description of each page (admin_sections,
# admin_section, admin_save), with the proof of identity (admin_proof) and Software update
# (admin_update_status, admin_update). The rules live in AdminModel.swift, which is Foundation
# only, so they are compiled and run here over the contract's examples, as the Android app's
# unit tests run the same rules (AdminModel.kt).
_ad = {p.name: p.read_text() for p in sorted((root / 'ios/Sources').glob('*.swift'))}
_admac = {p.name: p.read_text() for p in sorted((root / 'ios/Mac').glob('*.swift'))}
_admodel, _adapi, _adviews, _adupdate = _ad['AdminModel.swift'], _ad['AdminAPI.swift'], _ad['AdminViews.swift'], _ad['AdminUpdateView.swift']
_adfiles = {n: _ad[n] for n in ('AdminModel.swift', 'AdminAPI.swift', 'AdminViews.swift', 'AdminUpdateView.swift')}
_adcode = {n: re.sub(r'//[^\n]*', '', t) for n, t in _adfiles.items()}      # without comments
static_check(re.findall(r'^import (\w+)', _admodel, re.M) == ['Foundation'] and 'Decodable' not in _admodel and 'Platform.' not in _admodel
             and 'APIDate' not in _admodel and 'UserDefaults' not in _admodel,
             '4.45.0 administration: the rules (AdminModel.swift) are Foundation only, with no Decodable type (tests/ios_models.py) and nothing of the app, so they run here as written')
run_admin = 'import Foundation\n' + r'''func check(_ ok: Bool, _ label: String) { if !ok { print("FAIL: " + label); exit(1) }; print("PASS: " + label) }
func j(_ s: String) -> [String: Any] { (try! JSONSerialization.jsonObject(with: Data(s.utf8))) as! [String: Any] }
func answer(_ status: Int, _ s: String) -> AdminAnswer {
    let reply = j(s)
    return AdminAnswer(status: status, reply: reply, network: false, message: (reply["error"] as? String) ?? "")
}
let notProved = #"{"proved":false,"seconds_left":0,"lasts_minutes":10,"code_kind":"authenticator","code_waiting":false,"code_seconds_left":0,"microsoft":false}"#

// 1. The list of sections (the contract's example).
let home = parseAdminSections(j(#"""
{"ok":true,
 "sections":[
  {"id":"admin","title":"Administration","summary":"Add a team member, permission groups, weekly hours, billing details, note lock, record retention, scheduled reports","group":"People and organisation"},
  {"id":"users","title":"User management","summary":"Edit an account, reset sign-in methods, sign phones out, transfer a caseload, deactivate or delete","group":"People and organisation"},
  {"id":"settings","title":"Settings","summary":"Time zone","group":"System"},
  {"id":"offices","title":"Offices","summary":"Your locations","group":"People and organisation"},
  {"id":"later","title":"A later section","summary":"","group":"Something new"}
 ],
 "website_only":[
  {"title":"Installer","reason":"A new installation is set up on the website."},
  {"title":"Connect QuickBooks","reason":"QuickBooks asks you to sign in to Intuit in a browser.","url":"https://example.invalid/qbo.php"}
 ],
 "proof":\#(notProved)}
"""#))
check(home.groups.map(\.title) == ["People and organisation", "System", "Something new"]
      && home.groups[0].sections.map(\.id) == ["admin", "users", "offices"] && home.groups[2].sections.map(\.title) == ["A later section"],
      "admin_sections: the sections are listed under the server's group headings, in the order sent; a section a later server adds is listed too")
check(home.websiteOnly.count == 2 && home.websiteOnly[0].url == nil && home.websiteOnly[1].url == "https://example.invalid/qbo.php"
      && home.websiteOnly[0].reason == "A new installation is set up on the website.",
      "admin_sections: the steps done on the website come with the server's reason, and a page only when the server names one")
check(home.proof == AdminProof(proved: false, secondsLeft: 0, lastsMinutes: 10, codeKind: "authenticator", codeWaiting: false, codeSecondsLeft: 0, microsoft: false),
      "the proof status is read from the answer")

// 2. A section's blocks (the contract's examples, with a block and a field of kinds this app does not know).
let pageJSON = #"""
{"ok":true,"section":"settings","query":{"id":"2"},"title":"Settings","messages":[{"text":"Read just now.","type":"info"}],
 "blocks":[
  {"type":"text","text":"Each value here replaces the one in the server's config.php."},
  {"type":"chart","points":[1,2,3]},
  {"type":"link","label":"Open System health","section":"system_health","query":{}},
  {"type":"link","label":"Manage user Avery Madeup","section":"users","query":{"id":"1"}},
  {"type":"link","label":"My Account","url":"https://example.invalid/account.php","external":true},
  {"type":"heading","level":2,"text":"All users (1)","anchor":"users-list-h"},
  {"type":"table","caption":"All user accounts",
   "columns":["Name","Access","Caseload","Last sign-in","Status","Actions"],
   "rows":[{"title":"Avery Madeup avery@example.invalid",
     "values":[{"label":"Access","text":"Legacy: admin authenticator"},{"label":"Caseload","text":"0"},
               {"label":"Last sign-in","text":"never"},{"label":"Status","text":"Active"}],
     "links":[{"type":"link","label":"Manage user Avery Madeup","section":"users","query":{"id":"1"}}],
     "forms":[{"type":"form","id":"f9","section":"users","method":"post","query":{"id":"1"},"hidden":{"device_id":"7"},"fields":[],
       "actions":[{"label":"Report lost and wipe Test phone","name":"device_lost","value":"1","style":"danger",
                   "confirm":"Report Test phone lost? Entries not yet sent are lost.","proof":true}]}]}]},
  {"type":"heading","level":2,"text":"Microsoft Graph email","anchor":"graph-h"},
  {"type":"form","id":"f2","section":"settings","method":"post","query":{"id":"2"},"hidden":{"token":"abc","ids":["4","5"]},
   "fields":[
    {"type":"note","text":"Fields marked * are required."},
    {"type":"text","id":"graph_tenant_id","name":"graph_tenant_id","label":"Directory (tenant) ID","help":"","required":true,"value":"","format":"email","limits":{"max_length":12}},
    {"type":"multiline","id":"closure_reasons","name":"closure_reasons","label":"Why a case is closed (built-in)","help":"One per line.","required":false,"value":"Employed\nGoals met"},
    {"type":"number","id":"auth_warn_pct","name":"auth_warn_pct","label":"Warn when an authorization has used this percent","help":"","required":false,"value":"","placeholder":"80","limits":{"min":"1","max":"100","step":"1"}},
    {"type":"heading","text":"Sliding fee"},
    {"type":"toggle","id":"recording_enabled","name":"recording_enabled","label":"Let staff record sessions","help":"","required":false,"on_value":"1","value":false},
    {"type":"toggle","id":"already_on","name":"already_on","label":"Already on","help":"","required":false,"on_value":"yes","value":true},
    {"type":"choice","id":"brand_hipaa","name":"brand_hipaa","label":"Show the HIPAA rights section","help":"","required":false,"multiple":false,
     "options":[{"value":"","label":"Use config.php (no)"},{"value":"yes","label":"Yes"},{"value":"no","label":"No","group":"Other"}],"value":""},
    {"type":"choice","id":"perms","name":"perms[]","label":"Permissions","help":"","required":false,"multiple":true,
     "options":[{"value":"clients","label":"Clients"},{"value":"billing","label":"Invoices"},{"value":"admin","label":"User management"}],"value":["clients"]},
    {"type":"date","id":"privacy_training_on","name":"privacy_training_on","label":"Privacy training completed on","help":"","required":false,"value":"","limits":{"max":"2026-12-08"}},
    {"type":"time","id":"report_at","name":"report_at","label":"Send at","help":"","required":false,"value":"08:30"},
    {"type":"datetime","id":"starts","name":"starts","label":"Starts","help":"","required":false,"value":"2026-12-08T14:30"},
    {"type":"colour","id":"brand_color","name":"brand_color","label":"Main colour (#RRGGBB)","help":"","required":false,"value":"#123456","placeholder":"#1e40af"},
    {"type":"secret","id":"graph_client_secret","name":"graph_client_secret","label":"Client secret (none set)","help":"","required":false,"stored":false},
    {"type":"secret","id":"twilio_token","name":"twilio_token","label":"Auth token","help":"","required":false,"stored":true},
    {"type":"file","id":"icon","name":"icon","label":"A square PNG or JPEG picture","help":"","required":false,"accept":["image/png","image/jpeg"]},
    {"type":"text","id":"shown_sent","name":"shown_sent","label":"Shown and sent","help":"","required":false,"value":"kept","read_only":true,"send":true},
    {"type":"text","id":"shown_only","name":"shown_only","label":"Shown only","help":"","required":false,"value":"left out","read_only":true,"send":false},
    {"type":"slider","id":"odd","name":"odd","label":"A kind of field from a later server","help":"","required":false,"value":"5"},
    {"type":"link","label":"Open the public form","url":"https://example.invalid/refer.php","external":true}
   ],
   "actions":[{"label":"Save microsoft graph email","name":"save_group","value":"graph","style":"primary","proof":true},
              {"label":"Send a test email to me","name":"test_mail","value":"1","style":"secondary"},
              {"label":"Reload","name":null,"style":"secondary"},
              {"label":"Dimmed","name":"x","value":"1","style":"secondary","disabled":true},
              {"label":"Download the app kit (zip)","name":"kit","value":"1","style":"primary","proof":true,"website_only":true,
               "reason":"The app kit is a zip file for a computer.","url":"https://example.invalid/phone_apps.php"}]},
  {"type":"form","id":"f3","section":"settings","method":"get","query":{"id":"2"},"hidden":{"tab":"log"},
   "fields":[{"type":"text","id":"q","name":"q","label":"Find","help":"","required":false,"value":""},
             {"type":"toggle","id":"only_open","name":"only_open","label":"Only open","help":"","required":false,"on_value":"1","value":false}],
   "actions":[{"label":"Show","name":null,"style":"primary"}]},
  {"type":"form","id":"f4","section":"qbo","method":"post","query":{},"hidden":{},"website_only":true,"url":"https://example.invalid/qbo.php","fields":[],
   "actions":[{"label":"Connect","name":"connect","value":"1","style":"primary"}]}
 ],
 "proof":\#(notProved)}
"""#
let page = parseAdminPage(j(pageJSON))
let forms = page.forms
func form(_ id: String) -> AdminForm { forms.first { $0.id == id }! }
func field(_ id: String) -> AdminField { forms.flatMap(\.fields).first { $0.id == id }! }
let groups = AdminLayout.groups(page)
var kinds: [String] = []
for g in groups { for line in g.lines {
    switch line.kind {
    case .text: kinds.append("text")
    case .link(let l): kinds.append("link:" + l.label)
    case .row(let r): kinds.append("row:" + r.lines.joined(separator: ", "))
    case .empty: kinds.append("empty")
    case .formStart(let id): kinds.append("form:" + id)
    case .field(_, let f): kinds.append("field:" + f.id)
    case .action(_, let a): kinds.append("action:" + a.label)
    }
} }
check(page.title == "Settings" && page.section == "settings" && page.query == ["id": "2"] && page.messages.map(\.text) == ["Read just now."]
      && forms.map(\.id) == ["f9", "f2", "f3", "f4"] && page.anchors == ["users-list-h", "graph-h"],
      "admin_section: the title, the page's own query, its notices, its forms (a table row's too) and its anchors are read")
check(groups.compactMap(\.heading) == ["All users (1)", "All user accounts (1)", "Microsoft Graph email", "Sliding fee"]
      && AdminLayout.group(groups, anchor: "graph-h")?.heading == "Microsoft Graph email" && AdminLayout.group(groups, anchor: "nowhere") == nil
      && Set(groups.map(\.id)).count == groups.count,
      "headings (the page's, a table's caption with its count, a form's own) are the screen's groups, each with an id of its own; a save's anchor finds its heading")
check(!kinds.contains { $0.contains("chart") } && kinds.first == "text"
      && kinds.contains("link:Open System health") && kinds.contains("link:My Account")
      && kinds.contains("row:Avery Madeup avery@example.invalid, Access: Legacy: admin authenticator, Caseload: 0, Last sign-in: never, Status: Active"),
      "a block of a kind this app does not know is skipped and the rest is drawn; a table row's text is one item: its title, then label: text")
let rowAt = kinds.firstIndex { $0.hasPrefix("row:") }!
check(Array(kinds[(rowAt + 1)...(rowAt + 3)]) == ["link:Manage user Avery Madeup", "form:f9", "action:Report lost and wipe Test phone"],
      "a row's links and buttons are the next items after its text, each with the name the server gave it (which names the row)")
check(field("odd").type == "text" && kinds.contains("field:odd") && field("graph_tenant_id").format == "email" && field("graph_tenant_id").maxLength == 12,
      "a field of a kind this app does not know is a text box, so it can still be changed")
let external = page.blocks.compactMap { b -> AdminLink? in if case .link(let l) = b.item { return l }; return nil }
check(external.count == 3 && external[0].section == "system_health" && external[1].query == ["id": "1"] && external[2].url == "https://example.invalid/account.php" && external[2].external,
      "a link opens a section (with the query the server gave) or a website page")
check(AdminRules.label(field("graph_tenant_id")) == "Directory (tenant) ID (required)" && AdminRules.label(field("closure_reasons")) == "Why a case is closed (built-in)"
      && AdminRules.hint(field("closure_reasons")) == "One per line" && AdminRules.hint(field("auth_warn_pct")) == "for example 80; from 1 to 100"
      && AdminRules.hint(field("graph_tenant_id")) == "at most 12 characters" && AdminRules.hint(field("report_at")) == nil,
      "required is said in the field's label; the help, an example and the limits are one hint for the label (no stop of their own)")
check(AdminRules.secretNote(stored: true) == "A value is stored. Leave empty to keep it" && AdminRules.secretNote(stored: false) == "Nothing stored"
      && AdminRules.hint(field("twilio_token")) == "A value is stored. Leave empty to keep it" && AdminRules.hint(field("graph_client_secret")) == "Nothing stored"
      && AdminRules.text(field("twilio_token"), [:]) == "" && field("twilio_token").value == "",
      "a secret says only whether one is stored, and its box starts empty")
let danger = form("f9").actions[0]
check(danger.danger && danger.proof && danger.confirm == "Report Test phone lost? Entries not yet sent are lost." && form("f9").hidden["device_id"] as? String == "7"
      && form("f2").actions.map(\.label) == ["Save microsoft graph email", "Send a test email to me", "Reload", "Dimmed", "Download the app kit (zip)"]
      && form("f2").actions[3].disabled && form("f2").actions[4].websiteOnly && form("f2").actions[4].url == "https://example.invalid/phone_apps.php"
      && form("f2").mainAction?.label == "Save microsoft graph email" && form("f3").isFilter && form("f4").websiteOnly && form("f4").url == "https://example.invalid/qbo.php"
      && AdminRules.websiteLabel("Connect") == "Connect (on the website)",
      "buttons: danger, the confirmation sentence, needs-proof, dimmed and website-only are read; a filter form and a website-only form are known as such")

// 3. What is sent (admin_save), and what is never sent.
let f2 = form("f2")
let untouched = AdminRules.post(f2, action: f2.actions[0], entered: [:])
check(untouched["token"] as? String == "abc" && untouched["ids"] as? [String] == ["4", "5"] && untouched["save_group"] as? String == "graph"
      && untouched["graph_tenant_id"] as? String == "" && untouched["closure_reasons"] as? String == "Employed\nGoals met"
      && untouched["recording_enabled"] == nil && untouched["already_on"] as? String == "yes"
      && untouched["brand_hipaa"] as? String == "" && untouched["perms[]"] as? [String] == ["clients"]
      && untouched["privacy_training_on"] as? String == "" && untouched["report_at"] as? String == "08:30" && untouched["starts"] as? String == "2026-12-08T14:30"
      && untouched["brand_color"] as? String == "#123456" && untouched["odd"] as? String == "5"
      && untouched["shown_sent"] as? String == "kept" && untouched["shown_only"] == nil
      && untouched["graph_client_secret"] == nil && untouched["twilio_token"] == nil && untouched["icon"] == nil
      && untouched["test_mail"] == nil,
      "an untouched form is sent as a browser sends it: hidden values back untouched, the pressed button's name, a switch that is off left out, a read-only box by its send, and no secret and no file")
var entered: [String: AdminEntry] = [:]
entered = AdminRules.setting(.text("tenant-1"), for: field("graph_tenant_id"), in: entered)
entered = AdminRules.setting(.flag(true), for: field("recording_enabled"), in: entered)
entered = AdminRules.setting(.flag(false), for: field("already_on"), in: entered)
entered = AdminRules.setting(.text("yes"), for: field("brand_hipaa"), in: entered)
entered = AdminRules.setting(.list(["clients", "admin"]), for: field("perms"), in: entered)
entered = AdminRules.setting(.text("2026-12-01"), for: field("privacy_training_on"), in: entered)
entered = AdminRules.setting(.text(AdminRules.dateTime(day: "2026-12-09", time: "09:05")), for: field("starts"), in: entered)
entered = AdminRules.setting(.text("typed-secret"), for: field("twilio_token"), in: entered)
entered = AdminRules.setting(.file(AdminFile(name: "icon.png", data: Data([1, 2, 3]))), for: field("icon"), in: entered)
entered = AdminRules.setting(.text("changed"), for: field("shown_only"), in: entered)
let body = AdminRules.saveBody(f2, action: f2.actions[2], entered: entered)
let post = body["post"] as! [String: Any]
check(body["section"] as? String == "settings" && body["query"] as? [String: String] == ["id": "2"]
      && post["graph_tenant_id"] as? String == "tenant-1" && post["recording_enabled"] as? String == "1" && post["already_on"] == nil
      && post["brand_hipaa"] as? String == "yes" && post["perms[]"] as? [String] == ["clients", "admin"]
      && post["privacy_training_on"] as? String == "2026-12-01" && post["starts"] as? String == "2026-12-09T09:05"
      && post["twilio_token"] as? String == "typed-secret" && post["graph_client_secret"] == nil
      && post["shown_only"] == nil && post["save_group"] == nil && post["icon"] == nil
      && ((body["files"] as? [String: Any])?["icon"] as? [String: String]) == ["name": "icon.png", "data": "AQID"],
      "what was typed is sent: a secret only when typed, a chosen file under files (never in post), several choices as a list, a button with no name adds nothing")
check(AdminRules.dateTimeParts("2026-12-08T14:30") == ("2026-12-08", "14:30") && AdminRules.dateTimeParts("") == ("", "")
      && AdminRules.dateTime(day: "", time: "") == "",
      "a date and time is typed as a date box and a time box and sent as one value")
check(AdminRules.hasTyped(entered) && !AdminRules.hasTyped([:])
      && AdminRules.setting(.text(""), for: field("graph_tenant_id"), in: entered)["graph_tenant_id"] == nil
      && AdminRules.setting(.text(""), for: field("twilio_token"), in: entered)["twilio_token"] == nil,
      "a value put back to what the server has, and an emptied secret, are no longer something not saved yet")
let afterSave = AdminRules.withoutSecrets(f2.fields, entered)
check(afterSave["twilio_token"] == nil && afterSave["icon"] == nil && afterSave["graph_tenant_id"] == .text("tenant-1")
      && AdminRules.withoutForm(f2, entered).isEmpty,
      "when a save returns the typed secrets and the chosen file are emptied (whatever the answer); a saved form's typed values give way to the server's")
let f3 = form("f3")
check(AdminRules.filterQuery(f3, action: f3.actions[0], entered: ["q": .text("avery"), "only_open": .flag(true)]) == ["id": "2", "tab": "log", "q": "avery", "only_open": "1"]
      && AdminRules.readBody(section: "users", query: ["id": "2"])["query"] as? [String: String] == ["id": "2"] && AdminRules.readBody(section: "users", query: [:])["query"] == nil,
      "a filter form reads the section again with its values as the page's query; nothing is saved")
// Two forms of one page with the same field ids: what is typed in one never shows in the other.
let twins = parseAdminPage(j(#"""
{"ok":true,"section":"offices","query":{},"title":"Offices","messages":[],"blocks":[
 {"type":"form","id":"f1","section":"offices","method":"post","query":{},"hidden":{"id":"3"},"fields":[{"type":"text","id":"name","name":"name","label":"Name","help":"","required":true,"value":"North office"}],"actions":[{"label":"Save North office","name":"save","value":"1","style":"primary"}]},
 {"type":"form","id":"f2","section":"offices","method":"post","query":{},"hidden":{},"fields":[{"type":"text","id":"name","name":"name","label":"Name","help":"","required":true,"value":""}],"actions":[{"label":"Save the new office","name":"save","value":"1","style":"primary"}]}]}
"""#))
let twinKeys = twins.forms.map { $0.fields[0].key }
check(twinKeys == ["f1/name", "f2/name"]
      && AdminRules.post(twins.forms[1], action: nil, entered: ["f1/name": .text("Typed in the first")])["name"] as? String == ""
      && AdminRules.fieldErrors(twins.forms[1], ["name": "Name: give the office a name.", "other": "x"]) == ["name": "Name: give the office a name."],
      "two forms that share a field id keep what is typed apart; the server's errors go to the submitted form's fields by field id")

// 4. What a save's answer means.
func kind(_ o: AdminSaveOutcome) -> String {
    switch o {
    case .saved(let m, let next, let page, _): return "saved|\(m)|\(next?.section ?? "-")|\(next?.anchor ?? "-")|\(page == nil ? "-" : "blocks")"
    case .refused(let s, let e, _): return "refused|\(s)|\(e.keys.sorted().joined(separator: ","))"
    case .needsProof(let m, _): return "proof|\(m)"
    case .website(let m, let url): return "website|\(m)|\(url ?? "-")"
    case .leave(let m): return "leave|\(m)"
    case .signedOut: return "signedOut"
    case .unknown: return "unknown"
    case .stopped(let m): return "stopped|\(m)"
    }
}
func out(_ status: Int, _ s: String) -> String { kind(AdminRules.outcome(answer(status, s), section: "settings", query: [:])) }
check(out(200, #"{"ok":true,"message":"Email addresses saved.","next":{"section":"settings","page":"settings.php","query":{},"anchor":"mail-h"}}"#) == "saved|Email addresses saved.|settings|mail-h|-"
      && out(200, #"{"ok":true,"message":"Done.","next":null,"blocks":[{"type":"text","text":"What happened"}],"title":"Database upgrade"}"#) == "saved|Done.|-|-|blocks"
      && out(422, #"{"ok":false,"error":"Name: give the office a name.","errors":{"name":"Name: give the office a name."}}"#) == "refused|Name: give the office a name.|name"
      && out(403, #"{"ok":false,"error":"Confirm it is you first: this change needs your password and a code again. Nothing was changed.","proof_required":true,"proof":\#(notProved)}"#)
          == "proof|Confirm it is you first: this change needs your password and a code again. Nothing was changed."
      && out(403, #"{"ok":false,"error":"Your account does not have access to that area."}"#) == "leave|Your account does not have access to that area."
      && out(409, #"{"ok":false,"error":"This is done on the website.","website_only":true,"url":"https://example.invalid/qbo.php"}"#) == "website|This is done on the website.|https://example.invalid/qbo.php"
      && out(401, #"{"ok":false,"error":"Session expired."}"#) == "signedOut"
      && kind(AdminRules.outcome(.lost("No connection."), section: "settings", query: [:])) == "unknown"
      && kind(AdminRules.outcome(AdminAnswer(status: 504, reply: [:], network: false, message: "x"), section: "settings", query: [:])) == "unknown",
      "a save's answer: saved (read next, or show the blocks sent), refused with its field errors, proof needed, the website, permission gone, signed out, and not known when no answer came")
check(AdminRules.unknownResult.contains("It was not sent again") && AdminRules.unknownResult.contains("What you typed is still here"),
      "no answer: the app says it is not known whether it was saved, that it was not sent again and that what was typed is still here")

// 5. The proof of identity.
let id1 = String(repeating: "ab12", count: 16), id2 = String(repeating: "cd34", count: 16)
let proved = #"{"proved":true,"seconds_left":600,"lasts_minutes":10,"code_kind":"email","code_waiting":false,"code_seconds_left":0,"microsoft":false}"#
check(AdminRules.isProofId(id1) && !AdminRules.isProofId(id1.uppercased()) && !AdminRules.isProofId(String(id1.dropLast())) && !AdminRules.isProofId(nil),
      "a proof id is 64 small hex digits and nothing else")
check(AdminRules.proofIdAfter(action: "admin_proof", answer: answer(200, #"{"ok":true,"step":"code_required","code_expires_minutes":10}"#), held: id1) == nil
      && AdminRules.proofIdAfter(action: "admin_proof", answer: answer(200, #"{"ok":true,"step":"code_required","proof_id":"\#(id2)"}"#), held: nil) == nil
      && AdminRules.proofIdAfter(action: "admin_proof", answer: answer(200, #"{"ok":true,"proved":true,"proof_id":"\#(id2)"}"#), held: id1) == id2
      && AdminRules.proofIdAfter(action: "admin_proof", answer: answer(200, #"{"ok":true,"proved":true,"proof_id":"not-an-id"}"#), held: id1) == nil
      && AdminRules.proofIdAfter(action: "admin_proof", answer: answer(422, #"{"ok":false,"error":"That code is not correct.","tries_left":4}"#), held: id1) == id1,
      "the proof id is taken only from the answer that says proved: none from the password step (which ends the proof before it); a refused step changes nothing")
check(AdminRules.proofIdAfter(action: "admin_save", answer: answer(200, #"{"ok":true,"message":"Saved.","proof":\#(proved)}"#), held: id1) == id1
      && AdminRules.proofIdAfter(action: "admin_save", answer: answer(200, #"{"ok":true,"message":"Saved.","proof":\#(notProved)}"#), held: id1) == nil
      && AdminRules.proofIdAfter(action: "admin_section", answer: answer(200, #"{"ok":true,"proof":\#(notProved)}"#), held: id1) == nil
      && AdminRules.proofIdAfter(action: "admin_save", answer: answer(403, #"{"ok":false,"error":"Confirm it is you first.","proof_required":true}"#), held: id1) == nil
      && AdminRules.proofIdAfter(action: "admin_update", answer: answer(401, #"{"ok":false,"error":"Session expired."}"#), held: id1) == nil
      && AdminRules.proofIdAfter(action: "admin_update", answer: .lost("No connection."), held: id1) == id1
      && AdminRules.proofIdAfter(action: "admin_save", answer: answer(422, #"{"ok":false,"error":"Name: too long.","proof":\#(proved)}"#), held: id1) == id1,
      "the proof id is dropped when an answer says nothing is proved (a single-use step used it up), on proof_required and when the session ended; a refusal that keeps the proof keeps it")
let t0 = Date(timeIntervalSince1970: 1_800_000_000)
let standing = parseAdminProof(j(proved))!
var awaited = AdminProof(); awaited.codeWaiting = true; awaited.codeSecondsLeft = 300; awaited.codeKind = "email"
let needs = form("f2").actions[0], free = form("f2").actions[1]
check(AdminRules.provedNow(standing, receivedAt: t0, now: t0.addingTimeInterval(594)) && !AdminRules.provedNow(standing, receivedAt: t0, now: t0.addingTimeInterval(595))
      && !AdminRules.provedNow(nil, receivedAt: t0, now: t0) && !AdminRules.provedNow(AdminProof(), receivedAt: t0, now: t0)
      && AdminRules.askProofFirst(needs, proof: nil, receivedAt: t0, now: t0) && !AdminRules.askProofFirst(needs, proof: standing, receivedAt: t0, now: t0.addingTimeInterval(60))
      && AdminRules.askProofFirst(needs, proof: standing, receivedAt: t0, now: t0.addingTimeInterval(700)) && !AdminRules.askProofFirst(free, proof: nil, receivedAt: t0, now: t0),
      "a button that needs proof asks for it first unless one still stands (with a few seconds in hand); a button that needs none is sent")
check(AdminRules.codeStillWaiting(awaited, receivedAt: t0, now: t0.addingTimeInterval(120)) && !AdminRules.codeStillWaiting(awaited, receivedAt: t0, now: t0.addingTimeInterval(296))
      && !AdminRules.codeStillWaiting(standing, receivedAt: t0, now: t0) && !AdminRules.codeStillWaiting(nil, receivedAt: t0, now: t0),
      "while the password step's code is awaited the sheet opens at the code field (back from the mail or the authenticator app, also after the app lock): the password is not asked again")
check(AdminRules.codeDigits("123 456") == "123456" && AdminRules.codeDigits("12345") == nil && AdminRules.codeDigits("1234567") == nil
      && AdminRules.codeHint(kind: "email") == "from the email just sent to you" && AdminRules.codeHint(kind: "authenticator") == "from your authenticator app",
      "the code is six digits; its field says where the code comes from")
check(AdminRules.proofFailure(answer(422, #"{"ok":false,"error":"That code is not correct. Check the newest email.","errors":{"code":"That code is not correct."},"tries_left":4}"#), step: "code", microsoft: false)
          == .stay(message: "That code is not correct. Check the newest email. 4 tries left.", errors: ["code": "That code is not correct."], toPassword: false)
      && AdminRules.proofFailure(answer(422, #"{"ok":false,"error":"That code is not correct. 1 try left.","errors":{"code":"x"},"tries_left":1}"#), step: "code", microsoft: false)
          == .stay(message: "That code is not correct. 1 try left.", errors: ["code": "x"], toPassword: false)
      && AdminRules.proofFailure(answer(422, #"{"ok":false,"error":"Start again with your password.","tries_left":0}"#), step: "code", microsoft: false)
          == .stay(message: "Start again with your password.", errors: [:], toPassword: true)
      && AdminRules.proofFailure(answer(422, #"{"ok":false,"error":"Password incorrect.","errors":{"password":"Password incorrect."}}"#), step: "password", microsoft: false)
          == .stay(message: "Password incorrect.", errors: ["password": "Password incorrect."], toPassword: false)
      && AdminRules.proofFailure(answer(502, #"{"ok":false,"error":"The code could not be emailed. Try again."}"#), step: "password", microsoft: false)
          == .stay(message: "The code could not be emailed. Try again.", errors: [:], toPassword: false),
      "a wrong code shows the server's message and the tries left (once) and stays; no tries left goes back to the password; an email that could not be sent stays")
check(AdminRules.proofFailure(answer(429, #"{"ok":false,"error":"Too many incorrect codes. Wait 15 minutes."}"#), step: "code", microsoft: false) == .close(message: "Too many incorrect codes. Wait 15 minutes.", signedOut: false)
      && AdminRules.proofFailure(answer(403, #"{"ok":false,"error":"Too many incorrect passwords, so you were signed out."}"#), step: "password", microsoft: false)
          == .close(message: "Too many incorrect passwords, so you were signed out.", signedOut: true)
      && AdminRules.proofFailure(answer(403, #"{"ok":false,"error":"Microsoft did not confirm that you just entered your password."}"#), step: "password", microsoft: true)
          == .stay(message: "Microsoft did not confirm that you just entered your password.", errors: [:], toPassword: true)
      && AdminRules.proofFailure(.lost("No connection."), step: "code", microsoft: false) == .stay(message: "No connection. Nothing was changed.", errors: [:], toPassword: false),
      "locked for a while closes the sheet with the server's words; signed out everywhere hands over to the app's sign-in; a Microsoft refusal falls back to the password; nothing is sent again by itself")
// A save that waits for the proof: the request as it was built, sent once more and never twice.
let waiting = AdminPendingSave(form: f2, action: f2.actions[0], body: AdminRules.saveBody(f2, action: f2.actions[0], entered: entered))
let again = waiting.takeForRetry()
check(((again?["post"] as? [String: Any])?["graph_tenant_id"] as? String) == "tenant-1" && ((again?["post"] as? [String: Any])?["twilio_token"] as? String) == "typed-secret"
      && waiting.retried && waiting.takeForRetry() == nil,
      "after proof_required the same request, with everything that was typed, is sent once more; a second proof_required finds nothing to send (it is shown, not looped)")
check(AdminRules.proofWhy(serverMessage: nil, proof: awaited, device: "Mac").contains("emailed") && AdminRules.proofWhy(serverMessage: nil, proof: AdminProof(), device: "Mac").contains("authenticator app")
      && AdminRules.proofWhy(serverMessage: "Confirm it is you first: this change needs your password and a code again. Nothing was changed.", proof: nil, device: "phone").hasPrefix("Confirm it is you first: this change needs your password and a code again. Nothing was changed.")
      && AdminRules.proofTitle == "Confirm it is you",
      "the sheet says why it asks (the server's sentence when the server asked) and which code to expect")

// 6. Software update.
let statusJSON = #"""
{"ok":true,"update":{
  "installed_version":"4.44.1","source":"github","one_button":true,"available_version":"4.45.0",
  "available_notes":"What the release changes, as plain text lines","last_checked":"today at 9:02 am",
  "package":{"version":"4.45.0","notes":"- line\n- line","website_files":212,"job_files":9,"files_removed":1,
             "kept":[".htaccess"],"problems":[],"can_install":true,"summary":"It replaces 212 website files and 9 scheduled-job files."},
  "database":{"version":"4.42.0","needed":"4.42.0","upgrade_needed":false,"message":null},
  "backup":{"newest":"December 8, 2026 at 2:10 am","fresh":true,"message":"The newest database backup on the server was made December 8, 2026 at 2:10 am."},
  "interrupted":null,"installing":false,
  "job":{"state":"done","step":"install","from":"4.44.0","to":"4.44.1","finished_at":"2026-12-01T22:40:11-06:00","message":"Updated to version 4.44.1."},
  "minimum_app_build":null},
 "proof":\#(notProved)}
"""#
func update(_ change: (inout [String: Any]) -> Void = { _ in }) -> AdminUpdate {
    var u = j(statusJSON)["update"] as! [String: Any]
    change(&u)
    return parseAdminUpdate(u)!
}
let u = update()
check(u.installed == "4.44.1" && u.available == "4.45.0" && u.oneButton && u.source == "github" && u.lastChecked == "today at 9:02 am"
      && u.package?.version == "4.45.0" && u.package?.kept == [".htaccess"] && u.package?.canInstall == true && u.backupFresh && !u.upgradeNeeded
      && u.interrupted == nil && !u.running && u.canInstall && !u.canRestore && u.job?.state == "done" && parseAdminUpdate(nil) == nil,
      "admin_update_status: the installed and available versions, the package, the backup, the database and the last job are read")
check(!update { $0["one_button"] = false }.canInstall && !update { $0["installing"] = true }.canInstall && update { $0["installing"] = true }.running
      && !update { var p = $0["package"] as! [String: Any]; p["problems"] = ["The signature is not good."]; $0["package"] = p }.canInstall
      && !update { var p = $0["package"] as! [String: Any]; p["can_install"] = false; $0["package"] = p }.canInstall
      && !update { $0["package"] = NSNull() }.canInstall
      && update { $0["interrupted"] = ["from": "4.44.1", "to": "4.45.0", "at": "today"] }.canRestore,
      "Install is offered only for a downloaded package with no problems, with one-button updates on and nothing running; an install that was cut off offers putting the files back")
let install = AdminUpdateRules.installBody(version: "4.45.0", haveBackup: true)
check(Set(install.keys) == ["step", "confirm", "have_backup", "version"] && install["step"] as? String == "install" && install["confirm"] as? Bool == true
      && install["have_backup"] as? Bool == true && install["version"] as? String == "4.45.0"
      && Set(AdminUpdateRules.restoreBody.keys) == ["step", "confirm"] && AdminUpdateRules.restoreBody["step"] as? String == "restore",
      "install sends confirm, have_backup and the version that was shown; restore sends confirm")
check(AdminUpdateRules.installTitle("4.45.0") == "Install version 4.45.0?" && AdminUpdateRules.installText(u.package!, from: u.installed).contains("from version 4.44.1 to version 4.45.0")
      && AdminUpdateRules.restoreTitle(AdminInterrupted(from: "4.44.1", to: "4.45.0", at: "today")).contains("4.44.1")
      && AdminUpdateRules.restoreText(AdminInterrupted(from: "4.44.1", to: "4.45.0", at: "today")).contains("4.45.0")
      && AdminUpdateRules.restoreText(AdminInterrupted(from: "4.44.1", to: "4.45.0", at: "today")).contains("4.44.1"),
      "the confirmations name the versions: the one installed and the one to install; both versions when the previous files are put back")
check(AdminUpdateRules.stepResult(answer(200, #"{"ok":true,"message":"Updated to version 4.45.0."}"#)) == .done(message: "Updated to version 4.45.0.")
      && AdminUpdateRules.stepResult(.lost("No connection.")) == .watch
      && AdminUpdateRules.stepResult(AdminAnswer(status: 504, reply: [:], network: false, message: "Gateway")) == .watch
      && AdminUpdateRules.stepResult(answer(403, #"{"ok":false,"error":"Confirm it is you first.","proof_required":true}"#)) == .needsProof(message: "Confirm it is you first.")
      && AdminUpdateRules.stepResult(answer(409, #"{"ok":false,"error":"An update is being installed right now. Wait for it to finish."}"#)) == .alreadyRunning(message: "An update is being installed right now. Wait for it to finish.")
      && AdminUpdateRules.stepResult(answer(422, #"{"ok":false,"error":"Another update is being installed right now."}"#)) == .alreadyRunning(message: "Another update is being installed right now.")
      && AdminUpdateRules.stepResult(answer(409, #"{"ok":false,"error":"Busy.","update":{"installed_version":"4.44.1","installing":true}}"#)) == .alreadyRunning(message: "Busy.")
      && AdminUpdateRules.stepResult(answer(409, #"{"ok":false,"error":"A different package is waiting."}"#)) == .failed(message: "A different package is waiting.", leave: false)
      && AdminUpdateRules.stepResult(answer(422, #"{"ok":false,"error":"The update could not be installed."}"#)) == .failed(message: "The update could not be installed.", leave: false)
      && AdminUpdateRules.stepResult(answer(403, #"{"ok":false,"error":"No access."}"#)) == .failed(message: "No access.", leave: true)
      && AdminUpdateRules.stepResult(answer(401, #"{"ok":false,"error":"Session expired."}"#)) == .signedOut(message: "Session expired. Nothing was changed."),
      "an install's answer: done; no answer (or a gateway's) means ask the server how it is going, never send again; proof needed; another install running is followed; a refusal or a failure is said")
// The marker of what this device started: four values, for the account that started it.
let begun = AdminUpdateStarted(step: "install", version: "4.45.0", at: Date(timeIntervalSince1970: 1_796_797_433), owner: 7)
let kept = j(begun.stored)
check(Set(kept.keys) == ["step", "version", "at", "owner"] && begun.stored == #"{"at":1796797433,"owner":7,"step":"install","version":"4.45.0"}"#,
      "what is kept on the device about an install it started: the step, the version, the time and the account's number, and nothing else")
check(AdminUpdateStarted.parse(begun.stored, owner: 7)?.version == "4.45.0" && AdminUpdateStarted.parse(begun.stored, owner: 8) == nil
      && AdminUpdateStarted.parse(begun.stored, owner: 0) == nil && AdminUpdateStarted.parse(nil, owner: 7) == nil && AdminUpdateStarted.parse("not json", owner: 7) == nil
      && AdminUpdateStarted.parse(#"{"at":1,"owner":7,"step":"check","version":""}"#, owner: 7) == nil,
      "the marker is read only for the account that started it, and only for an install or a restore")
func report(_ r: AdminUpdateReport) -> String {
    switch r {
    case .running: return "running"
    case .ended(let ok, let message, let canRestore): return "\(ok ? "ok" : "failed")|\(canRestore ? "restore" : "-")|\(message)"
    }
}
let startedAt = "2026-12-09T06:23:54-06:00"
func jobNow(_ state: String, _ message: String, to: String = "4.45.0", step: String = "install", at: String = "2026-12-09T06:24:40-06:00") -> [String: Any] {
    ["state": state, "step": step, "from": "4.44.1", "to": to, "finished_at": at, "message": message]
}
let mine = AdminUpdateStarted(step: "install", version: "4.45.0", at: ISO8601DateFormatter().date(from: startedAt)!, owner: 7)
check(report(AdminUpdateRules.report(mine, update { $0["installing"] = true })) == "running"
      && report(AdminUpdateRules.report(mine, update { $0["job"] = jobNow("running", "") })) == "running"
      && report(AdminUpdateRules.report(mine, update { $0["installed_version"] = "4.45.0"; $0["job"] = jobNow("done", "Updated to version 4.45.0.") })) == "ok|-|Updated to version 4.45.0."
      && report(AdminUpdateRules.report(mine, update { $0["job"] = jobNow("failed", "The update could not be installed. The previous files were put back.") }))
          == "failed|-|The update could not be installed. The previous files were put back."
      && report(AdminUpdateRules.report(mine, update { $0["job"] = jobNow("interrupted", "The install was cut off."); $0["interrupted"] = ["from": "4.44.1", "to": "4.45.0", "at": "today"] }))
          == "failed|restore|The install was cut off.",
      "interrupted and resumed: on coming back the app says it is still running, or how the job this device started ended, with the server's own sentence")
check(report(AdminUpdateRules.report(mine, update { $0["installed_version"] = "4.45.0" })) == "ok|-|Updated: the server is now version 4.45.0."
      && report(AdminUpdateRules.report(mine, update())).hasPrefix("failed|-|The install of version 4.45.0 did not happen: the server is still version 4.44.1")
      && report(AdminUpdateRules.report(mine, update { $0["interrupted"] = ["from": "4.44.1", "to": "4.45.0", "at": "today"] })).hasPrefix("failed|restore|The install of version 4.45.0 was cut off part way")
      && report(AdminUpdateRules.report(mine, update { $0["job"] = jobNow("done", "Updated to version 4.44.1.", to: "4.44.1", at: "2026-12-01T22:40:11-06:00") })).hasPrefix("failed|-|The install of version 4.45.0 did not happen"),
      "an older job of the server's (another version, or ended before this one began) is never taken for this install: the versions decide")
let back = AdminUpdateStarted(step: "restore", version: "", at: mine.at, owner: 7)
check(report(AdminUpdateRules.report(back, update { $0["job"] = jobNow("restored", "The files of version 4.44.1 were put back.", to: "4.44.1", step: "restore") })) == "ok|-|The files of version 4.44.1 were put back."
      && report(AdminUpdateRules.report(back, update())).hasPrefix("ok|-|The previous files are back")
      && report(AdminUpdateRules.report(back, update { $0["interrupted"] = ["from": "4.44.1", "to": "4.45.0", "at": "today"] })).hasPrefix("failed|restore|The previous files have not been put back yet")
      && report(AdminUpdateRules.reportWithoutMarker(update { $0["installing"] = true })) == "running"
      && report(AdminUpdateRules.reportWithoutMarker(update())) == "ok|-|Updated to version 4.44.1.",
      "putting the previous files back is reported the same way; an install started somewhere else is followed too")
let poll0 = Date(timeIntervalSince1970: 1_800_000_000)
check(AdminUpdateRules.pollEvery == 5 && AdminUpdateRules.pollFor == 600 && AdminUpdateRules.keepPolling(since: poll0, now: poll0.addingTimeInterval(599))
      && !AdminUpdateRules.keepPolling(since: poll0, now: poll0.addingTimeInterval(600))
      && AdminRules.longWait == 600 && AdminRules.downloadWait == 120 && AdminRules.saveWait(section: "upgrade") == 600 && AdminRules.saveWait(section: "settings") == 120
      && AdminUpdateRules.lostConnection.contains("was not sent again") && AdminUpdateRules.stillUnknown.count > 20,
      "after a lost connection the status is asked every 5 seconds for up to 10 minutes; an install and the database upgrade wait 10 minutes for their one answer")
check(AdminUpdateRules.newer("4.45.0", than: "4.44.1") && !AdminUpdateRules.newer("4.44.1", than: "4.44.1") && !AdminUpdateRules.newer("4.44.1 (76)", than: "4.45.0")
      && AdminUpdateRules.newer("4.45", than: "4.44.9") && !AdminUpdateRules.newer(nil, than: "4.44.1")
      && AdminUpdateRules.appsNote(appVersion: "4.44.1", serverVersion: "4.45.0").contains("update this app")
      && AdminUpdateRules.appsNote(appVersion: "4.45.0", serverVersion: "4.45.0").contains("needs no update now")
      && AdminUpdateRules.appsNote(appVersion: "4.45.0", serverVersion: nil).hasSuffix("This app is version 4.45.0."),
      "the note about the apps compares the server's version with this app's")

// 7. Who sees Administration, and where its links may go.
check(AdminRules.entryShown(permsLoaded: true, perms: ["clients", "admin"]) && !AdminRules.entryShown(permsLoaded: false, perms: ["admin"])
      && !AdminRules.entryShown(permsLoaded: true, perms: ["clients", "billing"]) && !AdminRules.entryShown(permsLoaded: true, perms: []),
      "Administration is shown only once the server has said the account holds the Administration permission")
check(AdminRules.linkKind("https://cms.example.invalid/qbo.php", apiBase: "https://cms.example.invalid/api.php") == .inApp
      && AdminRules.linkKind("https://other.example.invalid/x", apiBase: "https://cms.example.invalid/api.php") == .browser
      && AdminRules.linkKind("http://cms.example.invalid/qbo.php", apiBase: "https://cms.example.invalid/api.php") == nil
      && AdminRules.linkKind("javascript:alert(1)", apiBase: "https://cms.example.invalid/api.php") == nil
      && AdminRules.linkKind("file:///etc/hosts", apiBase: "https://cms.example.invalid/api.php") == nil
      && AdminRules.linkKind("mailto:help@example.invalid", apiBase: "https://cms.example.invalid/api.php") == .other,
      "the website's own https page opens inside the app, another https page in the browser, and nothing else is opened")
'''
with tempfile.TemporaryDirectory(prefix='cms-admin-') as _adtmp:
    (Path(_adtmp) / 'main.swift').write_text(run_admin)
    (Path(_adtmp) / 'AdminModel.swift').write_text(_admodel)
    subprocess.run(['swiftc', '-module-cache-path', str(Path(_adtmp) / 'm'), str(Path(_adtmp) / 'main.swift'), str(Path(_adtmp) / 'AdminModel.swift'),
                    '-o', str(Path(_adtmp) / 't')], check=True)
    _adrun = subprocess.run([str(Path(_adtmp) / 't')], capture_output=True, text=True)
    print(_adrun.stdout, end='')
    static_check(_adrun.returncode == 0 and _adrun.stdout.count('PASS: ') >= 45,
                 '4.45.0 administration: the block parsing, what is sent, the proof rules and the update rules run over the contract\'s examples as the app runs them')

# Nothing of administration is written anywhere: no draft, no offline copy, no setting, no
# keychain item, no log, no pasteboard, no saved state. The one exception is the marker of an
# install this device started (four values, checked above), in AdminAPI.swift only.
_adbanned = ['DraftStore', 'OfflineCache', 'Keychain', 'NSLog', 'os_log', 'Logger(', 'print(', 'debugPrint(', 'dump(', 'Pasteboard', '@SceneStorage', '@AppStorage',
             'FileManager', '.write(to', 'NSUbiquitousKeyValueStore', 'restorationIdentifier', 'NSUserActivity', 'callCached', 'enqueue(', 'URLCache',
             '.accessibilityHint(', '.navigationDestination(', 'DatePicker', 'TextEditor(', '.pickerStyle(.segmented)']
_adfound = [f'{n}: {w}' for n, t in _adcode.items() for w in _adbanned if w in t]
static_check(not _adfound, '4.45.0 administration: the administration files keep nothing (no draft, offline copy, keychain item, log, pasteboard or saved state) and follow the app\'s rules for hints, links and pickers (%s)' % ', '.join(_adfound))
static_check(all('UserDefaults' not in _adcode[n] for n in ('AdminModel.swift', 'AdminViews.swift', 'AdminUpdateView.swift'))
             and re.findall(r'UserDefaults\.standard\.(\w+)\(([^\n]*)', _adcode['AdminAPI.swift']) == [
                 ('string', 'forKey: API.adminUpdateKey), owner: userId)'),
                 ('set', 'AdminUpdateStarted(step: step, version: version, at: Date(), owner: userId).stored, forKey: API.adminUpdateKey)')]
             and 'nonisolated static let adminUpdateKey = "adminUpdateStarted"' in _ad['API.swift']
             and 'UserDefaults.standard.removeObject(forKey: API.adminUpdateKey)' in swift_func(_ad['API.swift'], 'func clearAdminUpdateStarted() {'),
             '4.45.0 administration: the only thing kept on the device is the marker of an install it started (step, version, time, account number), under one key')
# The proof id: memory only, in API; sent in a header with admin_ actions only; dropped on lock, sign-out and session end.
_adsend = swift_func(_adapi, 'func admin(_ action: String, body: [String: Any]? = nil, wait: TimeInterval = AdminRules.wait) async -> AdminAnswer {')
_adwhere = sorted(n for n, t in {**_ad, **_admac}.items() if 'adminProofId' in t)
static_check(_adwhere == ['API.swift', 'AdminAPI.swift'] and 'private(set) var adminProofId: String?' in _ad['API.swift']
             and sum(t.count('X-Admin-Proof') for t in {**_ad, **_admac}.values()) == 1
             and 'guard action.hasPrefix("admin_")' in _adsend
             and 'if let proof = adminProofId { request.setValue(proof, forHTTPHeaderField: "X-Admin-Proof") }' in _adsend
             and 'queryItems = [URLQueryItem(name: "action", value: action)]' in _adsend
             and 'keepAdminProof(AdminRules.proofIdAfter(action: action, answer: answer, held: adminProofId, carried: carried), sentAt: drops)' in _adsend
             and 'adminProofId = drops == adminProofDrops ? id : nil' in swift_func(_ad['API.swift'], 'func keepAdminProof(_ id: String?, sentAt drops: Int) {')
             and 'adminProofId = nil\n        adminProofDrops += 1' in swift_func(_ad['API.swift'], 'func dropAdminProof() {'),
             '4.45.0 administration: the proof id is held in memory only, goes in the X-Admin-Proof header (never the address) with admin_ actions only, and an answer that arrives after a lock or sign-out never brings one back')
static_check('dropAdminProof()\n        clearAdminUpdateStarted()' in swift_func(_ad['API.swift'], 'func clearIdentity() {')
             and 'dropAdminProof()' in swift_func(_ad['API.swift'], 'func expireSession() {')
             and 'if locked { api.dropAdminProof() }' in _ad['CaseManagementApp.swift']
             and 'if status == 401 {\n            dropAdminProof()\n            expireSession()' in _adsend,
             '4.45.0 administration: the proof is dropped when the app locks, at sign-out, and when the session ends')
# One request, once: no wait-and-resend, no queue, no kept answer.
static_check(_adsend.count('API.session.data(for: request)') == 1 and 'request.cachePolicy = .reloadIgnoringLocalAndRemoteCacheData' in _adsend
             and not re.search(r'^\s*(?:while|for|repeat)\b|retry|idem|waitForSignIn|pendingSync', re.sub(r'//[^\n]*', '', _adsend), re.M | re.I)
             and 'guard token == sessionToken else' in _adsend and 'wipeIfReportedLost(response, data: data, sessionToken: sessionToken)' in _adsend
             and 'if reply.isEmpty, (200...299).contains(status) { return .lost(' in _adsend
             and not re.search(r'api\.(call|callDict|callCached|upload|enqueue)\(', _adcode['AdminViews.swift'] + _adcode['AdminUpdateView.swift']),
             '4.45.0 administration: an administration request is sent once (no resend, no offline queue, no kept answer), and an answer that cannot be read counts as none; the screens use nothing else of the API')
# The proof sheet.
_adsheet = _adviews[_adviews.index('struct AdminProofSheet: View {'):]
static_check('SecureField(macCaptionedTitle(Self.passwordLabel), text: $password)' in _adsheet and '.textContentType(.password)' in _adsheet
             and '.textContentType(.oneTimeCode)' in _adsheet and '@State private var password = ""' in _adsheet
             and re.search(r'let typed = password\n(?:[^\n]*\n){0,6}?\s*password = ""\n(?:[^\n]*\n){0,4}?\s*let answer = await api\.admin\("admin_proof", body: \["password": typed\]\)', _adsheet)
             and re.search(r'code = ""\n(?:[^\n]*\n){0,5}?\s*let answer = await api\.admin\("admin_proof", body: \["code": digits\]\)', _adsheet)
             and re.search(r'\.onValueChange\(of: lock\.locked\) \{ locked in\n(?:[^\n]*\n){0,3}?\s*password = ""\n\s*code = ""', _adsheet)
             and _adsheet.count('api.admin("admin_proof"') == 3 and 'body: ["microsoft_code": code, "code_verifier": verifier]' in _adsheet
             and 'MicrosoftSignIn.startURL(website: API.base, appId: appId,' in _adsheet and 'MicrosoftSignIn.callbackCode(url, appId: appId, pendingState: state)' in _adsheet
             and 'if request.proof?.microsoft == true {' in _adsheet
             and '.errorField(' in _adsheet and not re.search(r'^\s*(?:while|for|repeat)\b', re.sub(r'//[^\n]*', '', _adsheet), re.M),
             '4.45.0 administration: Confirm it is you: a secure password box that is never filled in and is emptied as it is sent (the system\'s password manager may offer it), then the code as its own request; both emptied under the lock; Microsoft through the app\'s own sign-in flow; nothing is tried again by itself')
# The section screen: one screen for every section, with the app's form and Mac conventions.
_adscreen = _adviews[_adviews.index('struct AdminSectionView: View {'):_adviews.index('struct AdminFieldView: View {')]
_admodelui = _adviews[_adviews.index('final class AdminSectionModel: ObservableObject {'):_adviews.index('struct AdminSectionView: View {')]
static_check(all(t in _adscreen for t in ('.macScrollingForm()', 'ErrorFocusing(error: model.error, proxy: proxy, bannerID: AdminRowID.error', '.macUnsavedChanges(model.hasEdits',
                                          '.macCommands(', 'ReadablePickers', '.accessibilityAddTraits(.isHeader)', '.destructiveTint()', '.navigationBarBackButtonHidden(',
                                          '.sheet(item: $model.proofRequest', '.fileImporter('))
             and 'AdminPendingSave(form: form, action: action, body: AdminRules.saveBody(form, action: action, entered: entered))' in _admodelui
             and 'if let waiting = pending, let body = waiting.takeForRetry() { send(waiting, body, api: api) } else { pending = nil }' in _admodelui
             and _admodelui.count('api.admin("admin_save"') == 1 and 'AdminRules.proofAgain' in _admodelui
             and 'if action.confirm != nil || action.danger {' in _admodelui
             and 'AdminRules.withoutSecrets(' in swift_func(_admodelui, 'private func clearSecrets(_ form: AdminForm) -> Bool {'),
             '4.45.0 administration: one screen draws every section: a scrolling form with one error summary, headings, an unsaved-changes guard, Command-S on the Mac, a confirmation for a destructive step, the proof sheet, and a save that is sent once more after proof with what was typed')
static_check('if nowLocked {\n            proof = nil' in swift_func(_admodelui, 'func lockChanged(_ nowLocked: Bool, api: API) {')
             and 'if page != nil, busy == nil { dropUnderLock() }' in swift_func(_admodelui, 'func lockChanged(_ nowLocked: Bool, api: API) {')
             and 'page = nil\n        groups = []' in swift_func(_admodelui, 'private func dropUnderLock() {')
             and 'entered' not in re.sub(r'//[^\n]*', '', swift_func(_admodelui, 'func lockChanged(_ nowLocked: Bool, api: API) {'))
             and 'place.lock(order: rowOrder)\n                home = nil' in _adviews
             and 'await load()\n                    if home != nil { restored += 1 }' in _adviews
             and 'update = nil' in swift_func(_adupdate, 'func lockChanged(_ nowLocked: Bool, api: API) {'),
             '4.45.0 administration: the server\'s answer is dropped when the app locks and read again after the unlock; what was typed stays in memory under the lock')
_adfield = _adviews[_adviews.index('struct AdminFieldView: View {'):_adviews.index('struct AdminProofRequest: Identifiable {')]
static_check(all(t in _adfield for t in ('TypedDateField(', 'TypedOptionalTimeField(', 'SecureField(', 'CaptionedField(label: label, text: text, prompt: "", lines: 3...12',
                                         'let entries: TypedEntries', '.helpInLabel(', '.errorField(', 'Picker(', 'Toggle('))
             and 'default:\n            CaptionedField(label: label, text: text, prompt: "", keyboard: keyboard, hint: hint, errorName: errorName)' in _adfield
             and 'struct TypedOptionalTimeField: View {' in _ad['TypedDates.swift']
             and 'entries(form.id).problem' in _admodelui,
             '4.45.0 administration: each kind of field has its control (typed date and time boxes, quiet pickers, switches, a secure box for a secret, long text), help is part of the label, and a kind this app does not know is a text box')
# Software update.
_adrun = swift_func(_adupdate, 'private func run(_ api: API, step confirmed: AdminConfirmedStep, retried: Bool) {')
_adwatch = swift_func(_adupdate, 'func watch(_ api: API, step: String) {')
static_check(_adrun.count('api.admin("admin_update"') == 1 and _adupdate.count('api.admin("admin_update"') == 2
             and _adrun.index('api.noteAdminUpdateStarted(step: step') < _adrun.index('api.admin("admin_update"')
             and 'let body = confirmed.body' in _adrun and 'AdminUpdateRules.installBody(version: version, haveBackup: haveBackup)' in _admodel
             and 'wait: AdminRules.longWait' in _adrun
             and 'case .watch:' in _adrun and 'watch(api, step: step)' in _adrun
             and 'if retried { fail(message + AdminRules.proofAgain) } else { askProof(step: confirmed, message: message) }' in _adrun
             and 'admin_update"' not in _adwatch and 'api.admin("admin_update_status")' in _adwatch
             and 'AdminUpdateRules.pollEvery' in _adwatch and 'AdminUpdateRules.keepPolling(since: since, now: Date())' in _adwatch
             and 'AdminUpdateRules.report(begun, u)' in swift_func(_adupdate, 'func load(_ api: API, afterUnlock: Bool = false) async {')
             and 'showFormError(AdminUpdateRules.backupMissing, in: &error, field: AdminUpdateModel.backupLabel)' in _adupdate
             and all(t in _adupdate for t in ('AdminUpdateRules.installTitle($0.version)', 'AdminUpdateRules.restoreTitle($0)', 'KBBlocksView(text:', '.macScrollingForm()',
                                              'AdminUpdateLink(title: "Open Settings", section: "settings")', 'AdminUpdateLink(title: "Open Database upgrade", section: "upgrade")',
                                              '"Installed version: \\(u.installed)"', 'AdminUpdateRules.appsNote(appVersion: appVersion, serverVersion: api.serverVersion)')),
             '4.45.0 administration: Software update: the versions, the notes with headings, the backup tick, a confirmation naming the version, the proof; install and restore are sent once, noted first, and followed by asking the status (never sent again); what happened is said on coming back')
# Who sees it, and where.
_addash = _ad['DashboardView.swift']
_admacapp = _admac['MacApp.swift']
static_check('var showsAdministration: Bool { AdminRules.entryShown(permsLoaded: permsLoaded, perms: perms) }' in _adapi
             and re.search(r'if api\.showsAdministration \{\n\s*MoreToolLink\(title: "Administration", subtitle: AdminRules\.entrySummary, systemImage: "gearshape\.2"\) \{ AdminHomeView\(\) \}\.onMac\("administration"\)', _addash)
             and 'case .administration: return api.showsAdministration' in _admacapp
             and 'if api.showsAdministration { row("Administration", "gearshape.2", .administration) }' in _admacapp
             and 'if api.showsAdministration {\n                Button("Administration") { MacActions.shared.request(.section(.administration)) }.disabled(!canSwitch)' in _admacapp
             and 'case .administration: AdminHomeView()' in _admacapp and '.account, .administration]' in _admacapp
             and 'section != .administration { stored = section.storageKey }' in _admacapp
             and 'guard api.showsAdministration, !loading, !lock.locked else { return }' in _adviews and 'Text(AdminRules.noPermission)' in _adviews
             and 'if answer.status == 403 { await api.refreshMe() }' in _adviews,
             '4.45.0 administration: the entry (the iPhone\'s More tools, the Mac\'s sidebar and Go menu) is shown only when `me` grants the Administration permission, the screens ask nothing without it, and the Mac never reopens at Administration')
_adhome = _adviews[_adviews.index('struct AdminHomeView: View {'):_adviews.index('struct AdminWebsiteStepView: View {')]
static_check('OpeningList(AdminRoute.self) {' in _adhome and '.routeDestination(for: AdminRoute.self) { AdminRouteScreen(route: $0) }' in _adhome
             and 'HeadedSection(group.title' in _adhome and 'HeadedSection(AdminRules.websiteGroup)' in _adhome and 'NavigationLink' not in _adhome
             and _adhome.count('OpenRow(value: AdminRoute.') == 2 and 'ScopedForEach(' in _adhome and not re.search(r'(?<!Scoped)(?<!ScopedIndexed)\bForEach\(', _adcode['AdminViews.swift'] + _adcode['AdminUpdateView.swift'])
             and 'if id == "update" { AdminUpdateView() } else { AdminSectionView(section: id, query: query, anchor: anchor) }' in _adviews
             and 'AdminRules.linkKind(text, apiBase: API.base.absoluteString)' in _adviews and 'InAppWebView(url: page.url)' in _adviews,
             '4.45.0 administration: the list of sections is an OpeningList under the server\'s group headings with "Done on the website" last; every loop is scoped; a website step opens the website\'s own https page inside the app')


# ---------------------------------------------------------------------------------------------
# 4.45.0 practice quizzes: a staff member writes a quiz for a client on a training track (or has
# AI draft one), reads and ticks every question, and assigns it; the client answers it in the
# portal; staff read every attempt. The iPhone and Mac screens are ClientQuizzes.swift. Its first
# part (the models and QuizRules) is Foundation only, so it is compiled and run here over the
# replies the contract captured (made-up people), as the Android app's unit tests run its rules.
_qz = {p.name: p.read_text() for p in sorted((root / 'ios/Sources').glob('*.swift'))}
_qzfile = _qz['ClientQuizzes.swift']
_qzmodel = _qzfile[_qzfile.index('// MARK: - Models and rules (Foundation only)'):_qzfile.index('// MARK: - Screens')]
_qzui = _qzfile[_qzfile.index('// MARK: - Screens'):]
_qzcode = re.sub(r'//[^\n]*', '', _qzui)       # the screens without comments
static_check(all(w not in re.sub(r'//[^\n]*', '', _qzmodel) for w in ('api.', 'APIDate', 'formatDate', 'Color.', ': View', '@State', 'announce(', 'DraftStore', 'UserDefaults'))
             and re.findall(r'^import (\w+)', _qzfile, re.M) == ['SwiftUI'],
             '4.45.0 quizzes: the models and rules of ClientQuizzes.swift use Foundation only (nothing of the app), so they run here as written')

run_quiz = 'import Foundation\n' + r'''func check(_ ok: Bool, _ label: String) { if !ok { print("FAIL: " + label); exit(1) }; print("PASS: " + label) }
let decoder = JSONDecoder(); decoder.keyDecodingStrategy = .convertFromSnakeCase
func decode<T: Decodable>(_ type: T.Type, _ json: String) -> T? { try? decoder.decode(type, from: Data(json.utf8)) }
func j(_ s: String) -> [String: Any] { (try! JSONSerialization.jsonObject(with: Data(s.utf8))) as! [String: Any] }
let limits = #""limits": {"questions_max": 10, "questions_new_min": 3, "title": 190, "intro": 2000, "prompt": 1000, "option": 300, "explanation": 1000, "topic": 500, "technology": 120, "note": 500, "options_min": 2, "options_max": 4}"#

// 1. quizzes: a track's list (the contract's captured reply).
let listJSON = #"""
{"ok": true, "client_id": 5, "quizzes": [
  {"id": 9, "track_id": 5, "track_title": "JAWS for the web", "title": "Headings on a web page", "language": "en", "source": "skill",
   "status": "Draft", "due_date": null, "assigned_at": null, "created_at": "2026-12-09 00:18:49", "questions": 3, "reviewed": 2, "attempts": 0,
   "latest_score": null, "latest_total": null, "latest_at": null, "latest_text": "", "best_score": null},
  {"id": 8, "track_id": 5, "track_title": "JAWS for the web", "title": "Headings on a web page", "language": "es", "source": "skill",
   "status": "Assigned", "due_date": "2026-12-23", "assigned_at": "2026-12-09 00:18:49", "created_at": "2026-12-09 00:18:48",
   "questions": "3", "reviewed": "3", "attempts": 2, "latest_score": 3, "latest_total": 3, "latest_at": "2026-12-09 00:18:49",
   "latest_text": "3 of 3 right", "best_score": "3"}
 ], "ai_available": true, \#(limits)}
"""#
let list = decode(QuizListResponse.self, listJSON)
check(list?.quizzes.count == 2 && list?.aiAvailable == true && list?.limits.intro == 2000 && list?.limits.questionsMax == 10, "quizzes decodes with ai_available and the limits")
let draftRow = list!.quizzes[0], assignedRow = list!.quizzes[1]
check(draftRow.status == "Draft" && draftRow.reviewed == 2 && draftRow.questions == 3 && draftRow.dueDate == nil && draftRow.latestScore == nil && draftRow.bestScore == nil,
      "a draft row: its ticks, no due date, no score")
check(assignedRow.questions == 3 && assignedRow.bestScore == 3 && assignedRow.latestText == "3 of 3 right" && assignedRow.dueDate == "2026-12-23" && assignedRow.language == "es" && assignedRow.attempts == 2,
      "an assigned row, with numbers the server sent as text: its due date, attempts, latest and best score")
check(QuizRules.rowLines(draftRow, showTrack: false, day: { "D" + $0 }) == ["Draft, 2 of 3 questions reviewed", "Not assigned"]
      && QuizRules.rowLines(assignedRow, showTrack: true, day: { "D" + $0 })
         == ["Assigned, 3 questions", "Due D2026-12-23", "Latest: 3 of 3 right, D2026-12-09 (2 attempts)", "Best: 3 of 3", "Track: JAWS for the web"],
      "a row's words: status, ticks or questions, due date, latest and best score, and the track on a client's record")
check(decode(QuizListResponse.self, #"{"ok": true, "quizzes": [{"title": "No id"}]}"#) == nil && decode(QuizListResponse.self, #"{"ok": true, "quizzes": []}"#)?.limits.title == 190,
      "a quiz without its id is refused, and a reply without limits uses the server's own sizes")

// 2. quiz_choices.
let choicesJSON = #"""
{"ok": true, "track_id": 5, "track_title": "JAWS for the web", "client_id": 5, "client_name": "Tamsin Okonkwo-Reyes", "default_language": "es",
 "languages": [{"value": "en", "label": "English"}, {"value": "es", "label": "Spanish"}], "ai_available": true, "ai_notes_available": false,
 "sources": [{"value": "topic", "label": "A topic I type"}, {"value": "skill", "label": "A curriculum skill"}, {"value": "notes", "label": "This track’s last 3 session notes"}],
 "types": [{"value": "choice", "label": "Multiple choice"}, {"value": "truefalse", "label": "True or false"}, {"value": "mix", "label": "A mix of both"}],
 "counts": [3, 4, 5, 6, 7, 8, 9, 10], "skills": [{"id": 1, "label": "JAWS basics: Move by heading on a web page"}], \#(limits)}
"""#
let choices = decode(QuizChoicesResponse.self, choicesJSON)
check(choices?.clientName == "Tamsin Okonkwo-Reyes" && choices?.defaultLanguage == "es" && choices?.languages.count == 2 && choices?.types.count == 3
      && choices?.counts == [3, 4, 5, 6, 7, 8, 9, 10] && choices?.skills.first?.id == 1 && choices?.aiAvailable == true && choices?.aiNotesAvailable == false,
      "quiz_choices decodes: the client, their language, the languages, kinds, counts and skills")
check(QuizRules.sources(choices!).map(\.value) == ["topic", "skill"]
      && QuizRules.sources(decode(QuizChoicesResponse.self, choicesJSON.replacingOccurrences(of: #""ai_notes_available": false"#, with: #""ai_notes_available": true"#)
                                                                        .replacingOccurrences(of: #"[{"id": 1, "label": "JAWS basics: Move by heading on a web page"}]"#, with: "[]"))!).map(\.value) == ["topic", "notes"],
      "session notes are offered only when the server says they can be used, and a curriculum skill only when there is one")
check(QuizRules.languageChoices([], current: "fr").map(\.value) == ["en", "es", "fr"] && QuizRules.languageChoices(choices!.languages, current: "es").count == 2,
      "the language picker keeps the quiz's own language choosable")

// 3. quiz: one quiz in full, with its attempts and the competency it can record.
let questionsJSON = #"""
[{"id": 14, "number": 1, "prompt": "Which key moves to the next heading on a web page?", "options": ["H", "T", "B", "F"], "correct": 1,
  "explanation": "H moves to the next heading. Shift+H moves to the one before.", "reviewed": true},
 {"id": 15, "number": 2, "prompt": "Which keys move to the previous heading?", "options": ["Shift+H", "Control+H", "Alt+H"], "correct": 1,
  "explanation": "Shift with a quick key moves backwards.", "reviewed": true},
 {"id": 16, "number": 3, "prompt": "True or false: pressing 2 moves to the next level 2 heading.", "options": ["True", "False"], "correct": 1,
  "explanation": "The number keys 1 to 6 move to the next heading of that level.", "reviewed": true}]
"""#
func quizJSON(status: String = "Assigned", canEdit: Bool = false, questions: String = questionsJSON, extra: String = "") -> String {
    #"""
    {"id": 8, "track_id": 5, "track_title": "JAWS for the web", "client_id": 5, "client_name": "Tamsin Okonkwo-Reyes", "title": "Headings on a web page",
     "intro": "Three questions about moving by heading with JAWS.", "language": "en", "source": "skill", "status": "\#(status)", "due_date": "2026-12-23",
     "assigned_at": "2026-12-09 00:18:49", "reviewed_at": "2026-12-09 00:18:49", "created_at": "2026-12-09 00:18:48", "can_edit": \#(canEdit),
     "questions": \#(questions), "unreviewed": [], "edit_token": "b329cd271bbfd28afab68c08281af71b9f473cd8b40b37c48ff199991625c2c9",
     "attempts": [
       {"id": 2, "submitted_at": "2026-12-09 00:18:49", "score": 3, "total": 3, "score_text": "3 of 3 right", "answers": [
         {"question_id": 14, "number": 1, "chosen": 1, "correct": 1, "right": true}, {"question_id": 15, "number": 2, "chosen": 1, "correct": 1, "right": true},
         {"question_id": 16, "number": 3, "chosen": 1, "correct": 1, "right": true}]},
       {"id": 1, "submitted_at": "2026-12-07 00:18:49", "score": 2, "total": 3, "score_text": "2 of 3 right", "answers": [
         {"question_id": 14, "number": 1, "chosen": 1, "correct": 1, "right": true}, {"question_id": 15, "number": 2, "chosen": 2, "correct": 1, "right": false},
         {"question_id": 16, "number": 3, "chosen": 0, "correct": 1, "right": false}]}],
     "in_progress": false,
     "competency": {"skill_id": 1, "skill": "Move by heading on a web page", "curriculum": "JAWS basics", "level": null,
       "note": "Practice quiz “Headings on a web page”: 3 of 3 right on Dec 9, 2026.",
       "levels": [{"value": 0, "label": "Not introduced"}, {"value": 1, "label": "Introduced"}, {"value": 2, "label": "With prompts"}, {"value": 3, "label": "Independent"}, {"value": 4, "label": "Mastered"}]}\#(extra)}
    """#
}
let full = decode(QuizResponse.self, #"{"ok": true, "quiz": \#(quizJSON()), "ai_available": true, \#(limits)}"#)
let quiz = full!.quiz
check(full?.aiAvailable == true && quiz.id == 8 && quiz.clientName == "Tamsin Okonkwo-Reyes" && quiz.status == "Assigned" && !quiz.canEdit && quiz.questions.count == 3
      && quiz.editToken.hasPrefix("b329cd27") && quiz.dueDate == "2026-12-23" && quiz.unreviewed.isEmpty,
      "quiz decodes: the client, the status, can_edit, the questions and the edit token")
check(quiz.questions[0].correct == 1 && quiz.questions[0].options == ["H", "T", "B", "F"] && quiz.questions[2].options.count == 2 && quiz.questions.allSatisfy { $0.reviewed },
      "a question's right answer is 1-based: correct 1 is the first answer")
check(quiz.attempts.count == 2 && quiz.attempts[0].scoreText == "3 of 3 right" && quiz.attempts[1].score == 2 && quiz.attempts[1].answers[1].chosen == 2
      && !quiz.attempts[1].answers[1].right && quiz.attempts[1].answers[2].chosen == 0,
      "every attempt decodes with its date, score and each answer chosen (0 is no answer)")
check(quiz.competency?.skill == "Move by heading on a web page" && quiz.competency?.level == nil && quiz.competency?.levels.map(\.value) == [0, 1, 2, 3, 4]
      && quiz.competency?.levels[3].label == "Independent" && quiz.competency?.note.contains("3 of 3 right") == true,
      "the competency a skill quiz can record: no level set by the score, the site's own level labels, a note to start from")
check(decode(QuizResponse.self, #"{"ok": true, "quiz": {"id": 8, "title": "No questions key", "status": "Draft"}}"#) == nil,
      "a quiz reply without its questions is refused, never shown as a quiz with none")
let wrong = QuizRules.answerWords(quiz.attempts[1].answers[1], in: quiz.questions)
let none = QuizRules.answerWords(quiz.attempts[1].answers[2], in: quiz.questions)
let right = QuizRules.answerWords(quiz.attempts[0].answers[0], in: quiz.questions)
check(wrong.prompt == "Which keys move to the previous heading?" && wrong.chosen == "Control+H" && wrong.verdict == "Not right." && wrong.rightAnswer == "Shift+H"
      && none.chosen == nil && none.verdict == "Not right." && none.rightAnswer == "True"
      && right.chosen == "H" && right.verdict == "Right." && right.rightAnswer == nil,
      "an answer in words: what was chosen (1-based) or no answer, Right. or Not right., and the right answer when it was not")
check(QuizRules.resultsSummary(quiz.attempts, dateTime: { "T" + $0.prefix(10) }) == "Latest: 3 of 3 right on T2026-12-09. Best: 3 of 3. Every attempt is kept."
      && QuizRules.attemptTitle(quiz.attempts[0], latest: true, dateTime: { "T" + $0.prefix(10) }) == "Latest attempt, T2026-12-09: 3 of 3 right"
      && QuizRules.attemptTitle(quiz.attempts[1], latest: false, dateTime: { "T" + $0.prefix(10) }) == "Attempt, T2026-12-07: 2 of 3 right",
      "the results line gives the latest and the best score, and each attempt its date and score")

// 4. Replies to changes.
let draftJSON = quizJSON(status: "Draft", canEdit: true)
let saved = decode(QuizWriteReply.self, #"{"ok": true, "id": 8, "message": "Quiz saved as a draft. The client cannot see it until you assign it.", "quiz": \#(draftJSON)}"#)
check(saved?.quiz?.canEdit == true && saved?.quiz?.status == "Draft" && saved?.message?.hasPrefix("Quiz saved as a draft.") == true && saved?.repeated == false,
      "save_quiz's reply carries the saved draft with its new edit token")
let assigned = decode(QuizWriteReply.self, #"{"ok": true, "id": 8, "status_now": "Assigned", "emailed": true, "why": "", "message": "Quiz assigned: “Headings on a web page”.", "quiz": \#(quizJSON()), "repeat": true}"#)
check(assigned?.statusNow == "Assigned" && assigned?.emailed == true && assigned?.quiz?.canEdit == false && assigned?.repeated == true,
      "assign_quiz's reply: the status, whether the client was emailed, and a repeat of a request sent twice")
let regen = decode(QuizWriteReply.self, #"{"ok": true, "id": 8, "question_id": 15, "message": "Question drafted again.", "quiz": \#(draftJSON)}"#)
let deleted = decode(QuizWriteReply.self, #"{"ok": true, "id": 9, "message": "Draft deleted: “Headings on a web page”."}"#)
let level = decode(QuizWriteReply.self, #"{"ok": true, "skill_id": 1, "level": 3, "message": "Competency level recorded for “Move by heading on a web page”."}"#)
check(regen?.questionId == 15 && deleted?.quiz == nil && deleted?.id == 9 && level?.level == 3 && level?.message?.hasPrefix("Competency level recorded") == true,
      "the replies to a question drafted again, a deleted draft and a recorded level decode")
check(decode(QuizWriteReply.self, #"{"ok": true, "id": 8, "quiz": {"id": 8, "title": "Broken"}}"#) == nil,
      "a change whose quiz cannot be read is an error (the form would otherwise keep an old edit token)")

// 5. What is sent.
var form = QuizRules.form(from: saved!.quiz!)
check(form.title == "Headings on a web page" && form.dueDate == "2026-12-23" && form.questions.count == 3 && form.questions[1].answers == ["Shift+H", "Control+H", "Alt+H", ""]
      && form.questions[0].correct == 1 && form.questions[0].serverId == 14 && form.questions.allSatisfy { $0.reviewed && !$0.remove },
      "the edit form holds the draft: four answer places for each question, the 1-based right answer, each tick as saved")
form.questions[1].correct = 3
form.questions[1].reviewed = false
let existing = QuizRules.saveBody(form, quizId: 8, trackId: 5, editToken: "tok-1")
let sentQuestions = existing["questions"] as! [[String: Any]]
check(existing["id"] as? Int == 8 && existing["edit_token"] as? String == "tok-1" && existing["track_id"] == nil && existing["idem_key"] == nil
      && existing["status"] == nil && existing["reviewed_by"] == nil && existing["due_date"] as? String == "2026-12-23" && existing["language"] as? String == "en",
      "an existing draft is saved with its id and the edit token it was opened with, and nothing that could assign it")
check(sentQuestions.count == 3 && sentQuestions[1]["id"] as? Int == 15 && sentQuestions[1]["correct"] as? Int == 3 && sentQuestions[1]["reviewed"] as? Bool == false
      && (sentQuestions[1]["options"] as? [String]) == ["Shift+H", "Control+H", "Alt+H", ""] && sentQuestions[0]["correct"] as? Int == 1
      && sentQuestions[0]["reviewed"] as? Bool == true,
      "the whole list of questions is sent in order, each with its id, its 1-based right answer and its own tick")
var fresh = QuizForm()
fresh.title = "Typing"
fresh.questions[0].prompt = "Which finger rests on F?"
fresh.questions[0].answers = ["Left index", "Right index", "", ""]
fresh.questions[0].correct = 1
let created = QuizRules.saveBody(fresh, quizId: nil, trackId: 5, editToken: nil)
check(created["track_id"] as? Int == 5 && created["id"] == nil && created["edit_token"] == nil && ((created["questions"] as? [[String: Any]])?.first?["id"] as? Int) == 0,
      "a new quiz is saved to its track, with no id or edit token (the screen adds a fresh idem_key)")
form.questions[0].remove = true
check((QuizRules.saveBody(form, quizId: 8, trackId: 5, editToken: "tok-1")["questions"] as! [[String: Any]]).map { $0["id"] as? Int } == [15, 16]
      && QuizRules.sentNumbers(form) == [2, 3],
      "a question ticked “Remove question n when I save” stays in the form and is left out of what is saved")
form.questions[0].remove = false
let ai = QuizRules.aiBody(trackId: 5, source: "skill", topic: "typed but not used", skillId: 1, technology: "", count: 3, type: "mix", language: "en")
let aiTopic = QuizRules.aiBody(trackId: 5, source: "topic", topic: "Reading tables", skillId: 1, technology: "JAWS", count: 5, type: "choice", language: "es")
check(ai["track_id"] as? Int == 5 && ai["source"] as? String == "skill" && ai["skill_id"] as? Int == 1 && ai["topic"] as? String == "" && ai["count"] as? Int == 3
      && ai["type"] as? String == "mix" && aiTopic["topic"] as? String == "Reading tables" && aiTopic["skill_id"] == nil && aiTopic["language"] as? String == "es",
      "an AI draft is asked for with the track, the source and only that source's own field")
let again = QuizRules.regenerateBody(quizId: 8, questionId: 15)
check(again["quiz_id"] as? Int == 8 && again["question_id"] as? Int == 15 && again.count == 2, "one question is drafted again by quiz_id and question_id")

// 6. The assign gate: nothing is sent while a question is not ticked.
let gate = QuizRules.assignGate(form)
check(!gate.canAssign && gate.unreviewed == [2]
      && gate.reason == "Tick “I reviewed this question” on every question before assigning. Not reviewed: question 2."
      && QuizRules.gateFields(gate) == ["Question 2, reviewed": "Not ticked as reviewed."],
      "assign is refused in the app while a question is not ticked, in the server's own sentence, and that tick is marked")
var all = form
all.questions[1].reviewed = true
all.questions.append(QuizFormQuestion())
check(QuizRules.assignGate(all).canAssign && all.questions[3].isBlank, "every question ticked can be assigned; a question left completely empty is not counted")
all.questions[3].prompt = "A new question"
check(QuizRules.assignGate(all).unreviewed == [4], "a question just written is not ticked: the app never ticks one itself")
all.questions[3].remove = true
check(QuizRules.assignGate(all).canAssign, "a question ticked to be removed is not counted")

// 7. Refusals.
let two = QuizRules.refusal(j(#"{"ok": false, "error": "Enter a title for the quiz.", "errors": {"title": "Enter a title for the quiz.", "q1_a2": "Enter answer 2. A question needs at least two answers."}}"#), fallback: "x")
check(two.summary == "Please fix the following. Title: Enter a title for the quiz. Question 1, answer 2: Enter answer 2. A question needs at least two answers."
      && two.field == nil && two.fields == ["Title": "Enter a title for the quiz.", "Question 1, answer 2": "Enter answer 2. A question needs at least two answers."] && !two.conflict,
      "several refused fields: one summary in the form's order, and each sentence tied to its field")
let one = QuizRules.refusal(j(#"{"ok": false, "error": "Choose the right answer.", "errors": {"q2_correct": "Choose the right answer."}}"#), fallback: "x", numbers: [1, 3])
check(one.summary == "Question 3, right answer: Choose the right answer." && one.field == "Question 3, right answer" && one.fields.count == 1,
      "one refused field is named with the number the form shows (a question ticked for removal is not sent), and takes VoiceOver")
let conflict = QuizRules.refusal(j(#"{"ok": false, "error": "This quiz changed. Reload it before saving.", "conflict": true}"#), fallback: "x")
check(conflict.conflict && conflict.summary == "This quiz changed. Reload it before saving." && conflict.fields.isEmpty, "a 409 with conflict true is the edit-token conflict")
check(QuizRules.conflictText(saved!.quiz!) == "This quiz changed after you opened it, so your changes were not saved. What you typed is still in the form below. The saved version now has the title “Headings on a web page”, 3 questions and the status Draft."
      && QuizRules.conflictText(quiz).hasSuffix("It is no longer a draft, so it cannot be changed.") && QuizRules.conflictText(nil).hasSuffix("still in the form below."),
      "after a conflict the form says what was typed is kept and what the saved version holds now")
let unreviewed = QuizRules.refusal(j(#"{"ok": false, "error": "Tick “I reviewed this question” on every question before assigning. Not reviewed: question 1, question 2.", "unreviewed": [1, 2], "unreviewed_ids": [14, 15]}"#), fallback: "x")
check(unreviewed.unreviewed == [1, 2] && unreviewed.unreviewedIds == [14, 15] && unreviewed.field == nil && unreviewed.summary.hasSuffix("Not reviewed: question 1, question 2.")
      && QuizRules.unreviewedFields(unreviewed, in: form) == ["Question 1, reviewed": "Not ticked as reviewed.", "Question 2, reviewed": "Not ticked as reviewed."],
      "the server's refusal to assign names the questions, and each of their ticks is marked")
check(QuizRules.refusal(nil, fallback: "Quiz not found on your caseload.").summary == "Quiz not found on your caseload."
      && QuizRules.refusal(j(#"{"ok": false, "error": "Type the topic the quiz should cover.", "errors": {"topic": "Type the topic the quiz should cover."}}"#), fallback: "x").field == "Topic",
      "a refusal with no fields is shown as it comes, and an AI request's field is named")
check(QuizRules.unanswered(.save).contains("Practice quizzes are saved on the server only: nothing is kept on this") && QuizRules.unanswered(.create).contains("What you typed is still here.")
      && QuizRules.unanswered(.change).contains("to send later."),
      "with no answer from the server the words say that quizzes are saved on the server only and nothing waits to be sent")

// 8. A question drafted again: only that question changes, and its tick is cleared.
var typedForm = QuizRules.form(from: saved!.quiz!)
typedForm.title = "A title typed since"
typedForm.questions[0].prompt = "Typed elsewhere and kept"
let uids = typedForm.questions.map(\.uid)
let regenerated = decode(PracticeQuiz.self, quizJSON(status: "Draft", canEdit: true, questions: questionsJSON
    .replacingOccurrences(of: "Which keys move to the previous heading?", with: "Which keys open the list of headings?")))!
check(QuizRules.applyRegenerated(&typedForm, from: regenerated, questionId: 15)
      && typedForm.questions[1].prompt == "Which keys open the list of headings?" && !typedForm.questions[1].reviewed
      && typedForm.title == "A title typed since" && typedForm.questions[0].prompt == "Typed elsewhere and kept" && typedForm.questions[0].reviewed
      && typedForm.questions.map(\.uid) == uids && !QuizRules.applyRegenerated(&typedForm, from: regenerated, questionId: 99),
      "drafting one question again replaces that question only and clears its tick; nothing typed elsewhere is touched")
let kept = QuizRules.form(from: saved!.quiz!, keeping: typedForm)
check(kept.questions.map(\.uid) == uids && QuizRules.signature(kept) == QuizRules.signature(QuizRules.form(from: saved!.quiz!)),
      "after a save the questions keep their place on the screen, and the form reads as unchanged")
var order = QuizRules.form(from: saved!.quiz!)
check(QuizRules.move(&order, at: 0, by: 1) && order.questions.map(\.serverId) == [15, 14, 16] && !QuizRules.move(&order, at: 0, by: -1) && !QuizRules.move(&order, at: 2, by: 1),
      "questions are put in order with buttons, one place at a time")

// 9. Words.
let sizes = QuizLimits()
check(QuizRules.grouped(2000) == "2,000" && QuizRules.grouped(190) == "190" && QuizRules.introHint(sizes) == "(optional) Shown to the client above the questions. Up to 2,000 characters."
      && QuizRules.titleHint(sizes) == "Up to 190 characters. The client sees it." && QuizRules.questionGroupHint(sizes) == "Two to four answers, each up to 300 characters.",
      "the sizes allowed are said inside each field's label, as the website writes them")
check(QuizRules.askAssign(title: "Headings on a web page", clientName: "Tamsin Okonkwo-Reyes") == "Save and assign this quiz to Tamsin Okonkwo-Reyes? They will see it in their portal: Headings on a web page."
      && QuizRules.askDelete(title: "Headings", clientName: "Tamsin Okonkwo-Reyes") == "Delete the draft quiz “Headings” for Tamsin Okonkwo-Reyes? This cannot be undone."
      && QuizRules.askClose(title: "Headings", clientName: "").hasPrefix("Close the quiz “Headings” for this client?")
      && QuizRules.askReopen(title: "Headings", clientName: "Tamsin Okonkwo-Reyes") == "Reopen the quiz “Headings” for Tamsin Okonkwo-Reyes? They will be able to take it again."
      && QuizRules.askRegenerate(number: 2, title: "Headings").hasPrefix("Draft question 2 of “Headings” again with AI? Your other changes are saved first."),
      "every confirmation names the quiz and the client, in the website's words")
check(QuizRules.regenerated(2) == "Your changes were saved, and question 2 was drafted again with AI. Read it and tick “I reviewed this question” when it is right."
      && QuizRules.removeTick(3) == "Remove question 3 when I save" && QuizRules.titleEdit("Headings", "Tamsin Okonkwo-Reyes") == "Edit practice quiz: Headings — Tamsin Okonkwo-Reyes"
      && QuizRules.draftNotice("Tamsin Okonkwo-Reyes", ai: true).hasSuffix("This draft was written by AI and can be wrong: check each right answer."),
      "the website's sentences for a question drafted again, the remove tick, the screen title and an AI draft")
let copies = QuizRules.copyChoices(own: (id: 5, label: "Tamsin Okonkwo-Reyes: JAWS for the web"),
                                   tracks: [(id: 5, client: "Tamsin Okonkwo-Reyes", title: "JAWS for the web"), (id: 7, client: "Ilse Brandvold", title: "Braille display")])
check(copies.map(\.id) == [5, 7] && copies[1].label == "Ilse Brandvold: Braille display", "a quiz can be copied to its own track or to another client's, each listed once")
'''
with tempfile.TemporaryDirectory(prefix='cms-quiz-') as _qztmp:
    (Path(_qztmp) / 'main.swift').write_text(run_quiz)
    (Path(_qztmp) / 'QuizModel.swift').write_text('import Foundation\n' + _qzmodel)
    subprocess.run(['swiftc', '-module-cache-path', str(Path(_qztmp) / 'm'), str(Path(_qztmp) / 'main.swift'), str(Path(_qztmp) / 'QuizModel.swift'),
                    '-o', str(Path(_qztmp) / 't')], check=True)
    _qzrun = subprocess.run([str(Path(_qztmp) / 't')], capture_output=True, text=True)
    print(_qzrun.stdout, end='')
    static_check(_qzrun.returncode == 0 and _qzrun.stdout.count('PASS: ') >= 35,
                 '4.45.0 quizzes: the contract\'s replies decode, what is sent is right (1-based answers, the edit token), and the assign gate, the refusals and the words run as the app runs them')
    # tests/ios_models.py builds every Decodable struct of the app alone: the quiz models, taken
    # out the same way, must build without QuizRules or anything of the app.
    _qzalone = ['import Foundation\n']
    for _m in re.finditer(r'\bstruct\s+\w+\s*:\s*[^\n{]*\bDecodable\b[^\n{]*\{', _qzfile):
        _depth, _end = 1, _m.end()
        while _depth:
            _depth += {'{': 1, '}': -1}.get(_qzfile[_end], 0)
            _end += 1
        _qzalone.append(_qzfile[_m.start():_end])
    (Path(_qztmp) / 'alone.swift').write_text('\n'.join(_qzalone))
    _qzcheck = subprocess.run(['swiftc', '-module-cache-path', str(Path(_qztmp) / 'm'), '-typecheck', str(Path(_qztmp) / 'alone.swift')], capture_output=True, text=True)
    static_check(_qzcheck.returncode == 0 and len(_qzalone) == 17,
                 '4.45.0 quizzes: the 16 Decodable models build alone, as tests/ios_models.py builds them (%s)' % _qzcheck.stderr.strip()[:300])

# Where the quizzes are shown, and to whom.
_qzsection = between(_qzui, 'struct PracticeQuizzesSection: View {', '// MARK: The sheet')
_qzhw = _qz['DocumentsAndHomework.swift']
_qztrack = _qz['TrackDetailView.swift']
static_check('private var offered: Bool { api.quizzesOffered }' in _qzsection
             and 'QuizRules.offered(serverSays: quizzesEnabled, canClients: can("clients"), server445: serverAtLeast(4, 45))' in _qzcode
             and 'if offered {' in _qzsection and 'guard offered else { return }' in _qzsection
             and 'PracticeQuizzesSection(clientId: clientId,' in between(_qzhw, 'struct HomeworkSection: View {', 'private func homeworkSpoken(')
             and 'clientName: clientName, reloadToken: reloadToken)' in _qzhw
             and 'HomeworkSection(clientId: clientId, tracks: detail.tracks, reloadToken: sectionReload, clientName: detail.client.name)' in _qz['ClientsView.swift']
             and re.search(r'hoursSection\n(\s*//[^\n]*\n)*\s*PracticeQuizzesSection\(trackId: track\.id,', _qztrack)
             and _qzhw.count('.sectionLoad(id: reloadToken) { await load() }') == 2,
             '4.45.0 quizzes: "Practice quizzes" is a section under a client\'s homework and on a track, only with client access and on a server that has quizzes (4.45.0)')
static_check('        .macNewCommand("Write a Practice Quiz", enabled: api.quizzesOffered) { showingNewQuiz = true }\n        #endif' in _qztrack
             and 'Write a Practice Quiz (on a training track)' in (root / 'MAC-APP.md').read_text() and 'New Practice Quiz' not in _qztrack and 'static let write = "Write a practice quiz"' in _qzfile
             and '.sheet(isPresented: $showingNewQuiz, onDismiss: {\n            announceSheetResult()\n            quizReload += 1' in _qztrack
             and 'QuizSheet(start: .write, trackId: track.id,' in _qztrack,
             '4.45.0 quizzes: File › Write a Practice Quiz (Command-N, the button\'s own words) while a track is in front on the Mac, in a sheet the track\'s screen owns')
static_check('|| action == "quiz_ai_draft"' in swift_func(_qz['API.swift'], 'private static func waitsOnAI(_ action: String, body: [String: Any]?) -> Bool {'),
             '4.45.0 quizzes: a quiz drafted by AI is waited for as the other AI requests are')
static_check('let reply: QuizListResponse = try await api.call("quizzes", query: query)' in _qzsection
             and 'HeadedSection(loaded ? "\\(QuizRules.name) (\\(quizzes.count))" : QuizRules.name)' in _qzsection
             and 'ScopedForEach("quiz", quizzes) { quiz in' in _qzsection and 'Text(QuizRules.empty)' in _qzsection
             and 'QuizRules.rowLines(quiz, showTrack: trackId == nil, day: { formatDate($0) })' in _qzsection
             and '.accessibilityElement(children: .ignore)\n            .accessibilityLabel(Text(quizText(quiz.title, language: quiz.language)' in _qzsection
             and all(('.accessibilityLabel(quizNamed(%s, quiz.title, language: quiz.language))' % w) in _qzsection
                     for w in ('openText', '"Delete draft"', '"Close the quiz"', '"Reopen the quiz"'))
             and _qzsection.count('.controlSize(.largeTarget)') == 4 and '.destructiveTint()' in _qzsection
             and all(('QuizRules.%s(title: quiz.title, clientName: client(of: quiz))' % a) in _qzsection for a in ('askDelete', 'askClose', 'askReopen'))
             and 'if aiAvailable {\n                        Button { open(.draftWithAI) }' in _qzsection and 'aiAvailable = reply.aiAvailable' in _qzsection
             and 'announceAfterDismiss(reply.message ?? done)' in _qzsection,
             '4.45.0 quizzes: each quiz is its words as one item (status, due date, latest and best score) and then visible buttons named with the quiz; delete, close and reopen ask first, naming the quiz and the client; "Draft with AI" only when the server says it is on')
# The app's rules for forms, lists and the Mac, kept in the new screens.
_qzbanned = ['.accessibilityHint(', '.navigationDestination(', 'NavigationLink', 'DatePicker', 'TextEditor(', '.pickerStyle(.segmented)', '.controlSize(.large)',
             '.buttonStyle(.borderedProminent)', '.background(.quaternary', '.task(id: reloadToken)', 'enqueue(', 'callCached', 'OfflineCache', 'UserDefaults', '.onChange(']
_qzfound = [w for w in _qzbanned if w in _qzcode]
_qzloops = [l.strip() for l in _qzcode.split('\n') if re.search(r'(?<!Scoped)(?<!ScopedIndexed)\bForEach\(', l)]
static_check(not _qzfound and len(_qzloops) == 10 and all(re.search(r'\{ \w+ in Text\(.*\)\.tag\(', l) for l in _qzloops),
             '4.45.0 quizzes: no hints, links, date pickers or text editors of its own, no offline queue or kept copy for quizzes, and every loop is scoped (a plain ForEach only lists a picker\'s choices) (%s)' % ', '.join(_qzfound))
static_check(_qzcode.count('ErrorFocusForm(inNavigationStack: true, error: error, title:') == 4 and _qzcode.count('.discardChangesGuard(hasChanges: hasChanges, busy: busy') == 3
             and _qzcode.count('RoutedStack {') == 1 and 'if typed.refuses(&error) { return nil }' in _qzcode
             and 'TypedDateField("Due date", day: $form.dueDate, entries: typed, allowsEmpty: true)' in _qzcode
             and _qzcode.count('CaptionedField(label:') >= 8 and 'lines: 2...6' in _qzcode and _qzcode.count('.helpInLabel(') + _qzcode.count('HelpedPicker(') >= 12
             and _qzcode.count('.quizFieldError(') >= 16 and 'transformEnvironment(\\.formErrorTarget)' in _qzcode and 'transformEnvironment(\\.formErrorClaim)' in _qzcode
             and 'showFormError(refusal.summary, in: &error, field: field)' in _qzcode and 'showFormError(prefix + refusal.summary, in: &error)' in _qzcode,
             '4.45.0 quizzes: each screen is a scrolling form with one error summary that takes VoiceOver, errors tied to their fields, help inside labels, a typed date box, multi-line boxes and a discard guard')
# Seen in the running iPhone app's accessibility tree: a picker with help added to its label was read
# with its name and its choice twice, and a ticked box kept "Not ticked as reviewed." So a picker's
# help is in its label on the Mac only (on the iPhone it is said with the notice or the button beside
# it, never as a new stop), and a tick's error goes as soon as the box is ticked.
static_check('quizPickerHelp' not in _qzcode and 'phoneNotesHelp' not in _qzcode
             # Round 1 (WI1, WI7): every quiz picker is a HelpedPicker (help in its title on the iPhone, in its label on the Mac).
             and not re.search(r'(?<![A-Za-z])Picker\(', _qzcode) and _qzcode.count('HelpedPicker(') >= 10
             and not re.search(r'Picker\([^\n]*\{\n(?:[^\n]*\n){1,4}?\s*\}\n\s*\.helpInLabel\(', _qzcode)
             and 'HelpedPicker("Copy to (required)", help: QuizRules.copyHelp, errorName: "Copy to", selection: $copyTo)' in _qzcode
             and 'errors: shownFieldErrors,' in _qzcode and 'for (index, question) in form.questions.enumerated() where question.reviewed {' in _qzcode
             and 'if !fieldErrors.isEmpty { fieldErrors = [:]; error = nil }\n        askingAssign = true' in _qzcode,
             '4.45.0 quizzes: a picker is read once on the iPhone (its help is in its label on the Mac only and is said with the notice or the button on the iPhone), and a ticked box no longer carries "Not ticked as reviewed."')
_qzq = between(_qzui, 'private struct QuizQuestionSection: View {', '/// The editor of a draft')
static_check('HeadedSection("Question \\(number)")' in _qzq and 'Text("Choose the right answer").tag(0)' in _qzq
             and all(('Text("Answer %d").tag(%d)' % (n, n)) in _qzq for n in (1, 2, 3, 4))
             and 'Toggle(QuizRules.reviewedTick, isOn: $question.reviewed)\n                .accessibilityLabel("\\(QuizRules.reviewedTick) (question \\(number))")' in _qzq
             and 'Toggle(QuizRules.removeTick(number), isOn: $question.remove)' in _qzq
             and 'Button("Move question \\(number) up") { move(-1) }' in _qzq and 'Button("Move question \\(number) down") { move(1) }' in _qzq
             and 'Button("Draft question \\(number) again with AI") { askingRegenerate = true }' in _qzq
             and 'QuizRules.askRegenerate(number: number, title: quizTitle)' in _qzq and '.onMove' not in _qzcode and '.onDrag' not in _qzcode
             and not re.search(r'\breviewed\s*=\s*true\b', _qzfile) and 'tick all' not in _qzcode.lower(),
             '4.45.0 quizzes: each question is a headed section with a quiet right-answer picker ("Answer 1" to "Answer 4"), its own "I reviewed this question" tick that only a person sets, the website\'s remove tick, and buttons (not dragging) to move it or draft it again')
_qzedit = between(_qzui, 'private struct QuizEditForm: View {', '// MARK: An assigned or closed quiz')
_qzpress = swift_func(_qzedit, 'private func pressAssign() {')
_qzassign = swift_func(_qzedit, 'private func assign() async {')
_qzregen = swift_func(_qzedit, 'private func regenerate(_ uid: String) async {')
_qzsave = swift_func(_qzedit, 'private func save(knownDraft: Bool = false) async -> String? {')
static_check('Button("Save and assign to \\(them)") { pressAssign() }' in _qzedit and 'api.call' not in _qzpress
             and _qzpress.index('guard gate.canAssign else {') < _qzpress.index('showFormError(gate.reason, in: &error)') < _qzpress.index('askingAssign = true')
             and 'fieldErrors = QuizRules.gateFields(gate)' in _qzpress
             and 'QuizRules.askAssign(title: form.title.trimmingCharacters(in: .whitespacesAndNewlines), clientName: clientName)' in _qzedit
             and _qzassign.index('guard await save(knownDraft: true) != nil else { return }') < _qzassign.index('api.call("assign_quiz"')
             and 'body["idem_key"] = assignIdem.key(for: body)' in _qzassign and 'fieldErrors = QuizRules.unreviewedFields(refusal, in: form)' in _qzassign
             and 'showFormError(QuizRules.savedNotAssigned + refusal.summary, in: &self.error)' in _qzassign
             and 'assigned(reply.message ?? "Quiz assigned to \\(them).", changesLost: changesLost)' in _qzassign
             and (lambda f: f.index('onDone(message') < f.index('dismiss()'))(swift_func(_qzedit, 'private func assigned(_ message: String, changesLost: Bool) {')),
             '4.45.0 quizzes: "Save and assign" sends nothing while a question is not ticked (the server\'s sentence in the one summary, each tick marked), asks first naming the quiz and the client, saves, then assigns; the server\'s own refusal is shown the same way')
static_check('QuizRules.saveBody(form, quizId: quiz?.id, trackId: track, editToken: editToken)' in _qzsave and 'if isNew { body["idem_key"] = saveIdem.key(for: body) }' in _qzsave
             and 'if refusal.conflict {\n                await showConflict()' in _qzsave and 'numbers: sent)' in _qzsave
             and 'showFormError(QuizRules.conflictText(saved), in: &error)' in _qzedit
             and 'Button("Save my version over the saved one") { Task { await saveOver() } }' in _qzedit and 'editToken = saved.editToken' in swift_func(_qzedit, 'private func saveOver() async {')
             and '"Load the saved version" : "Discard my changes and load the saved version"' in _qzedit
             and 'form = ' not in swift_func(_qzedit, 'private func showConflict() async {'),
             '4.45.0 quizzes: a draft is saved with its edit token; after "this quiz changed" what was typed stays, and the saved version is loaded or replaced only when the person says so')
static_check(_qzregen.index('guard await save() != nil else { return }') < _qzregen.index('api.call("quiz_ai_draft"')
             and 'QuizRules.regenerateBody(quizId: quizId, questionId: questionId)' in _qzregen and 'QuizRules.applyRegenerated(&form, from: fresh' in _qzregen
             and 'form = QuizRules.form(' not in _qzregen and 'let message = QuizRules.regenerated(number)' in _qzregen
             and 'showFormError(QuizRules.savedNotDrafted + refusal.summary, in: &self.error)' in _qzregen,
             '4.45.0 quizzes: a question is drafted again after the other changes are saved; only that question is replaced in the form, and the website\'s sentence says so')
static_check('DraftStore.save(["form": String(decoding: data, as: UTF8.self), "token": editToken, "track": trackId.map(String.init) ?? ""]' in _qzedit
             and '.onValueChange(of: form) { _ in keepDraft() }' in _qzedit and 'DraftStore.load(key: draftKey, owner: api.userId)' in _qzedit
             and 'Text(QuizRules.restoredDraft)' in _qzedit and 'announceAfterDismiss("Your unsaved changes to this practice quiz were restored.")' in _qzedit
             and _qzedit.count('DraftStore.clear(key: draftKey, owner: api.userId)') >= 6
             and 'Button("Delete this draft", role: .destructive) { askingDelete = true }\n                    .destructiveTint()' in _qzedit
             and 'QuizRules.askDelete(title: quiz.title, clientName: clientName)' in _qzedit,
             '4.45.0 quizzes: what is typed in a draft is kept on the device until it is saved or discarded and comes back when the quiz is opened again; deleting a draft asks first, naming it')
_qzai = between(_qzui, 'private struct QuizAIDraftForm: View {', '// MARK: The editor (a draft)')
static_check('QuizRules.aiBody(trackId: trackId, source: source, topic: topic, skillId: skillId, technology: technology,' in _qzai and 'body["idem_key"] = idem.key(for: body)' in _qzai
             and 'ForEach(QuizRules.sources(choices)) { choice in Text(choice.label).tag(choice.value) }' in _qzai
             and 'return QuizRules.notesHelp(available: choices.aiNotesAvailable, reason: choices.notesUnavailableReason, redaction: api.aiRedaction)' in _qzai
             and 'if first { language = reply.defaultLanguage }' in _qzai and 'Text(QuizRules.aiNotice(clientName) + " " + QuizRules.aiSends)' in _qzai
             and 'announce(QuizRules.aiDrafting)' in _qzai and 'show(.edit(quiz, aiAvailable: true' in _qzai
             and 'showQuizRefusal(QuizRules.refusal(refused, fallback: fallback), error: &self.error, fields: &fieldErrors)' in _qzai
             and 'let fallback = API.isAITimeout(error) ? QuizRules.aiDraftTimedOut : quizFailure(error, .create)' in _qzai,
             '4.45.0 quizzes: "Draft with AI" offers what the server offers for the track, starts in the client\'s language, says what is sent to the AI service, shows the server\'s refusals as they come, and opens the draft in the editor to be reviewed')
_qzread = _qzui[_qzui.index('private struct QuizReadView: View {'):]
static_check('HeadedSection("Results (\\(quiz.attempts.count))")' in _qzread and 'QuizRules.answerWords(answer, in: quiz.questions)' in _qzread
             and 'Image(systemName: words.right ? "checkmark.circle" : "xmark.circle").accessibilityHidden(true)' in _qzread
             and 'AttributedString(". \\(words.verdict)")' in _qzread and 'AttributedString(" The right answer: ")' in _qzread and 'AttributedString("no answer")' in _qzread
             and 'HeadedSection("Record competency")' in _qzread and 'Text("Choose a level").tag(nil as Int?)' in _qzread and '@State private var level: Int?' in _qzread
             and 'ForEach(competency.levels) { choice in Text(choice.label).tag(choice.value as Int?) }' in _qzread
             and not re.search(r'\blevel\s*=\s*[^=n\s]', re.sub(r'self\.level = nil', '', _qzread)) and 'QuizRules.scoreSetsNoLevel' in _qzread
             and 'api.call("quiz_competency", body: ["id": shown.id, "level": level, "note": note]' in _qzread
             and 'HelpedPicker("Copy to (required)", help: QuizRules.copyHelp, errorName: "Copy to", selection: $copyTo)' in _qzread and 'var body: [String: Any] = ["id": shown.id, "track_id": copyTo]' in _qzread
             and 'Button("Close this quiz") { askingClose = true }' in _qzread and 'Button("Reopen this quiz") { askingReopen = true }' in _qzread
             and 'inProgress' not in _qzread,
             '4.45.0 quizzes: results give every attempt with its date and score and each answer in words (the symbol only decorates); a competency level is chosen by the person, never set from the score; close, reopen and copy as a draft')


# 4.45.0 round 1: Mac navigation and keyboard
import json as _fm_json
_fm_nav = (root / 'ios/Sources/MacNavigation.swift').read_text()
_fm_app = (root / 'ios/Mac/MacApp.swift').read_text()
_fm_keys = (root / 'ios/Mac/MacRowKeys.swift').read_text()
_fm_web = (root / 'ios/Mac/MacWebView.swift').read_text()
_fm_size = (root / 'ios/Mac/MacTextSize.swift').read_text()
_fm_doc = (root / 'MAC-APP.md').read_text()
_fm_src = {p.name: p.read_text() for p in (root / 'ios/Sources').glob('*.swift')}
_fm_back = between(_fm_nav, '@MainActor final class MacBack: ObservableObject {', '\n}\n')
_fm_unsaved = between(_fm_nav, '@MainActor final class MacUnsaved: ObservableObject {', '\n}\n')
static_check('while let sheet = window.attachedSheet { window = sheet }' in _fm_back
             and 'NSWindow.willBeginSheetNotification' in _fm_back and 'NSWindow.didEndSheetNotification' in _fm_back
             and 'if self.canGoBack { self.canGoBack = false }' in _fm_back and 'guard answering != nil || opening == 0 else { return nil }' in _fm_back
             and 'ask(item.what, on: front) { [weak front] in MacBack.shared.whileAnswering(for: front, action) }' in _fm_unsaved
             and 'guard let target = front, can(target) else { refresh(); return }' in _fm_back
             and 'if let box = windows[target.id] { return box.window != nil && box.window === window }' in _fm_back
             and 'routers.last' not in _fm_nav
             and 'back.refresh()\n            guard back.canGoBack else { return }' in _fm_unsaved
             and 'guard !back.sheetInFront else { return }' in _fm_unsaved and 'guard !asking, !alertUp else { return }' in _fm_unsaved
             and 'sheetOpen' not in _fm_unsaved
             and 'alert.beginSheetModal(for: window)' in _fm_unsaved and 'alert.addButton(withTitle: keepTitle)' in _fm_unsaved
             and '.background(MacWindowOf { [id] window in MacBack.shared.setWindow(id, window) }' in between(_fm_nav, 'struct MacBackTarget: ViewModifier {', '\n}\n')
             and _fm_web.count('.macBackAction(canGoBack: model.canGoBack) { model.back() }') == 2
             and 'Button("Back") { MacUnsaved.shared.leaving(backOnly: true) { MacBack.shared.back() } }\n                .keyboardShortcut("[", modifiers: .command)\n                .disabled(!ready || !back.canGoBack)' in _fm_app,
             '4.45.0 W1: Go › Back (Command-[) belongs to the window in front (the app\'s window or the sheet on top): under a question, an alert or a sheet with nothing to go back to it is off and does nothing, so a second Command-[ cannot discard unsaved work or pop the screen under a website page')
_fm_guard = between(_fm_nav, 'private struct MacUnsavedChanges: ViewModifier {', '\n}\n')
static_check('.navigationBarBackButtonHidden(ownBack)' in _fm_guard
             and 'Button { MacUnsaved.shared.leaving(backOnly: true) { MacBack.shared.back() } } label: {\n                            Label("Back", systemImage: "chevron.backward")' in _fm_guard
             and 'private var ownBack: Bool { has && askBack == nil && visible && back.stackCanGoBack(in: token.window) }' in _fm_guard,
             '4.45.0 IC-5: a screen that holds unsaved changes and has no question of its own replaces the toolbar\'s Back with one that asks first')
static_check('let _ = (latest.commands = commands)' in _fm_nav and 'latest.run(command.title)' in _fm_nav
             and 'guard let command = commands.first(where: { $0.title == title }), command.enabled else { return }' in _fm_nav
             and 'let _ = (latest.action = action)' in _fm_app and '{ [latest] in latest.action() }' in _fm_app,
             '4.45.0 IC-3: a menu command (Actions, File › New) runs the action the screen built last, so Command-S saves the form in front, not the one that was in front when the screen appeared')
_fm_handle = between(_fm_app, '    static func handle(_ event: NSEvent) -> NSEvent? {\n        // A list has the keyboard', '\n    }\n')
static_check('guard let event = MacRowKeys.handle(event) else { return nil }' in _fm_handle and 'MacRowKeys.install()' in _fm_app
             and _fm_nav.count('.accessibilityIdentifier(MacRowKeys.rowIdentifier)') == 2
             and '.accessibilityIdentifier(MacRowKeys.rowIdentifier)' in between(_fm_app, 'private func sectionRow(_ title: String', '\n    }\n')
             and all(role in _fm_keys for role in ('"AXButton"', '"AXCheckBox"', '"AXPopUpButton"', '"AXMenuButton"', '"AXLink"'))
             and 'as? NSTableView' in _fm_keys,
             '4.45.0 W2/MC5/MR5: with a list in front, Tab goes to the controls inside the selected row (bordered or not), the arrows move among them and Space or Return presses; a row that is itself opened with Return is not taken for a control')
static_check('"accessibilityPerformPress"' in _fm_keys and 'static var voiceOverRunning: () -> Bool = { NSWorkspace.shared.isVoiceOverEnabled }' in _fm_keys
             and 'final class MacRowRing: NSView' in _fm_keys
             and 'CGEvent' not in _fm_keys and 'NSEvent.addGlobalMonitor' not in _fm_keys and '.post(' not in _fm_keys,
             '4.45.0 W2: the row controls are pressed through their own accessibility press, with a ring drawn round the one in focus; it is off while VoiceOver runs, and no key event is ever posted')
_fm_goal = between(_fm_src['TrackDetailView.swift'], 'struct GoalTemplatePicker: View {', '    private func load(announceResult: Bool) async {')
_fm_clients = between(_fm_src['BookingsView.swift'], 'private struct NewRecordClientList: View {', '    private func choice(_ name: String, id: Int?) -> some View {')
static_check('#if os(macOS)\n        // 4.45.0 (W3)' in _fm_clients and '.macChooserSearch(text: $query, prompt: "Search clients by name")\n        #else\n        .searchable(' in _fm_clients
             and '.macChooserSearch(text: $query, prompt: "Tool, task or keyword") {' in _fm_goal
             and '#if os(macOS)\n                .accessibilityLabel("Area")\n                #else\n                .pickerStyle(.navigationLink)\n                #endif' in _fm_goal and '.pickerStyle(.menu)' not in _fm_goal
             and 'Button("Back to the goal") { dismiss() }.keyboardShortcut(.cancelAction)' in _fm_goal
             and 'ToolbarItem(placement: .cancellationAction) { Button("Cancel") { choosing = false } }' in _fm_src['BookingsView.swift']
             and 'TextField("", text: $text)' in _fm_nav and '.accessibilityLabel(prompt)' in _fm_nav and '.onSubmit { onSubmit() }' in _fm_nav,
             '4.45.0 W3: on the Mac both choosers have a search box that is always shown and named, Escape presses Cancel or Back to the goal, and the goal templates\' Area is a pop-up menu in its row (no pushed list without a Cancel)')


def _fm_lum(rgb):
    def lin(v):
        v = v / 255.0
        return v / 12.92 if v <= 0.04045 else ((v + 0.055) / 1.055) ** 2.4
    return 0.2126 * lin(rgb[0]) + 0.7152 * lin(rgb[1]) + 0.0722 * lin(rgb[2])


def _fm_ratio(a, b):
    x, y = sorted((_fm_lum(a), _fm_lum(b)), reverse=True)
    return (x + 0.05) / (y + 0.05)


_fm_fill = tuple(int(h, 16) for h in re.search(
    r'static let fill = Color\(\.sRGB, red: 0x(\w\w) / 255\.0, green: 0x(\w\w) / 255\.0, blue: 0x(\w\w) / 255\.0, opacity: 1\)', _fm_nav).groups())
_fm_dark_secondary = [tuple(int(c['color']['components'][k], 16) for k in ('red', 'green', 'blue'))
                      for c in _fm_json.loads((root / 'ios/Sources/Assets.xcassets/CMSSecondaryText.colorset/Contents.json').read_text())['colors']
                      if any(a.get('value') == 'dark' for a in c.get('appearances', []))]
static_check(_fm_ratio((255, 255, 255), _fm_fill) >= 7 and _fm_dark_secondary and all(_fm_ratio(c, _fm_fill) >= 7 for c in _fm_dark_secondary)
             and _fm_ratio((0xFF, 0xB0, 0xA9), _fm_fill) >= 7
             and '.environment(\\.colorScheme, keyboard ? .dark : scheme)' in _fm_nav
             and '.listRowBackground(selected ? MacRowFill(keyboard: keyboard, dark: scheme == .dark) : nil)' in _fm_nav
             and _fm_nav.count('.modifier(MacRowHighlight(value: AnyHashable(value)))') == 2
             and _fm_nav.count('.modifier(MacListSelection(selection: ') == 2,
             '4.45.0 W4: the selected row of a list draws its own highlight (navy with the dark-appearance colours when the list has the keyboard, an outline when it does not), so its second-level and red text reach 7:1: white %.1f, second level %.1f, red %.1f'
             % (_fm_ratio((255, 255, 255), _fm_fill), min([_fm_ratio(c, _fm_fill) for c in _fm_dark_secondary] or [0]), _fm_ratio((0xFF, 0xB0, 0xA9), _fm_fill)))
static_check(all(('func webView(_ webView: WKWebView, ' + name) in _fm_web for name in
                 ('runJavaScriptAlertPanelWithMessage message: String', 'runJavaScriptConfirmPanelWithMessage message: String',
                  'runJavaScriptTextInputPanelWithPrompt prompt: String', 'runOpenPanelWith parameters: WKOpenPanelParameters'))
             and 'guard let url = frame.request.url ?? web.url, isOwnPage(url) else { return nil }' in _fm_web
             and _fm_web.count('guard let window = askingWindow(frame) else {') == 4
             and 'alert.addButton(withTitle: "OK")\n        alert.addButton(withTitle: "Cancel")' in _fm_web
             and 'field.setAccessibilityLabel(question)' in _fm_web and 'let panel = NSOpenPanel()' in _fm_web
             and 'panel.beginSheetModal(for: window)' in _fm_web and 'runModal' not in _fm_web
             and 'Button("Done") { onDone() }.keyboardShortcut(.cancelAction)' in _fm_web
             and 'private func isOwnPage(_ url: URL) -> Bool { url.scheme == "https" && url.host == home.host }' in _fm_web,
             '4.45.0 IC-6: a website page shown in the Mac app can ask (confirm, alert, prompt) and choose a file: each is a dialog on the page\'s own window with named buttons, only for the website\'s own pages; Done and Escape still close the sheet')
static_check('MacWebContent(web: model.web, hidden: lock.locked)' in _fm_web and 'if view.isHidden != hidden { view.isHidden = hidden }' in _fm_web,
             '4.45.0 W13: under the app lock the website page in the window is hidden as a view, so VoiceOver cannot read it and a click cannot reach it')
_fm_sidebar = between(_fm_app, 'struct MacSidebar: View {', '/// "A newer Mac app, <version>, is available."')
static_check('@FocusState private var focused: Bool' in _fm_sidebar and '.focused($focused)' in _fm_sidebar
             and '.onChange(of: focused) { _, has in if !has, highlighted != shown { highlighted = shown } }' in _fm_sidebar,
             '4.45.0 W8: when the sidebar gives up the keyboard its highlight returns to the section shown')
static_check('Text(title)\n                .font(MacTextSize.sidebarRow)' in _fm_sidebar and 'Image(systemName: systemImage).font(MacTextSize.sidebarRow)' in _fm_sidebar
             and '.fixedSize(horizontal: false, vertical: true)' in _fm_sidebar and 'minHeight: MacTextSize.current.minRowHeight' in _fm_sidebar
             and 'max: (360 * MacTextSize.current.scale).rounded())' in _fm_app
             and 'static var sectionHeading: Font? { current == .standard ? nil : .headline }' in _fm_size
             and 'static var sidebarRow: Font? { current == .standard ? nil : .body }' in _fm_size
             and 'extension Section where Parent == MacSectionTitle, Content: View, Footer == EmptyView {\n    init(_ title: String, @ViewBuilder content: () -> Content) {\n        self.init(content: content, header: { MacSectionTitle(title: title) })' in _fm_size
             and 'Text(title).font(MacTextSize.sectionHeading).accessibilityAddTraits(.isHeader)' in swift_decl(_fm_size, 'struct MacSectionTitle: View')
             and 'Section { content } header: { Text(title).font(MacTextSize.sectionHeading).accessibilityAddTraits(.isHeader) }' in _fm_nav
             and 'rows, the sidebar and section headings larger together' in _fm_size and 'the sidebar\'s rows and the section headings of lists too' in _fm_doc,
             '4.45.0 MR3/W9: the Text size also sizes the sidebar\'s rows and the section headings of lists (nothing at Standard); a long sidebar name wraps and the sidebar can be made wider with the step')
_fm_new = {m.group(1) for name, text in _fm_src.items() for m in re.finditer(r'\.macNewCommand\("([^"]+)"', text)}
_fm_actions = {m.group(1) for name, text in list(_fm_src.items()) + [('MacWebView.swift', _fm_web)]
               for m in re.finditer(r'MacCommand\("([^"]+)"', text)}
static_check({'Add Client', 'Add Task', 'Add Equipment', 'Add Reservation', 'Add Booking', 'Add Contract', 'Add Device Request', 'Add Cohort',
              'Add Article', 'Add Worksite Assessment', 'Report an Incident', 'New Session', 'New Message'} <= _fm_new
             and all(('"%s"' % title) in _fm_src[name] and ('.macNewCommand("%s"' % title.title().replace(' An ', ' an ')) in _fm_src[name]
                     for name, title in (('ClientsView.swift', 'Add client'), ('TasksView.swift', 'Add task'), ('EquipmentView.swift', 'Add equipment'),
                                         ('EquipmentView.swift', 'Add reservation'), ('BookingsView.swift', 'Add booking'), ('ContractsView.swift', 'Add contract'),
                                         ('ProcurementView.swift', 'Add device request'), ('ProgramsView.swift', 'Add cohort'), ('KnowledgeView.swift', 'Add article'),
                                         ('AccommodationsView.swift', 'Add worksite assessment'), ('IncidentsView.swift', 'Report an incident'),
                                         ('ScheduleView.swift', 'New session'), ('MessagesView.swift', 'New message')))
             and 'MacCommand(showClosed ? "Hide Closed" : "Show Closed")' in _fm_src['IncidentsView.swift']
             and 'Button(showClosed ? "Hide closed" : "Show closed")' in _fm_src['IncidentsView.swift'],
             '4.45.0 W10: each File › New command and the Incidents command carry their button\'s own words')
static_check('guard owner != nil, windowKnown else { return true }' in _fm_app and 'return window == nil || MacBack.shared.frontWindow === window' in _fm_app
             and 'func runMic() { if inFront() { mic?() } }' in _fm_app
             and '.disabled(!ready || !voice.micEnabled || !voice.inFront(sheets: back.sheetDepth))' in _fm_app,
             '4.45.0 W12: Command-Shift-M is not the assistant\'s microphone while another sheet is in front of the assistant')
_fm_keys_doc = ['Command-N', 'Command-F', 'Command-[', 'Command-R', 'Command-1 to Command-5', 'Shift-Command-N', 'Command-E', 'Command-U', 'Command-L',
                'Command-S', 'Shift-Command-M', 'Shift-Command-S', 'Shift-Command-P', 'Command-Return', 'Option-Tab', 'Command-Colon', 'Command-Semicolon',
                'Space or Return presses', 'Escape, or Shift-Tab on the first control', 'Return starts a new line', 'Keyboard navigation']
_fm_keyed = {(m.group(1), m.group(2)) for name, text in _fm_src.items() for m in re.finditer(r'MacCommand\("([^"]+)", key: "(\w)"(, shift: true)?', text)}
static_check(all(k in _fm_doc for k in _fm_keys_doc)
             and all(title in _fm_doc for title in _fm_new if 'Practice Quiz' not in title)
             and all(title in _fm_doc for title in _fm_actions)
             and all(title in _fm_doc for title in ('Show All Tasks, Including Done', 'Show Open Tasks Only', 'Show Closed', 'Hide Closed', 'Filters',
                                                    'Stop the Voice Assistant', 'Pause Recording', 'Resume Recording', 'Stop Recording',
                                                    'Sign Out…', 'User Guide', 'Privacy Policy', 'Refresh', 'Administration'))
             and {key for _, key in _fm_keyed} <= {'n', 'e', 'u', 'l'}
             and 'every control is reachable with Tab' not in _fm_doc and 'In sheets, Return chooses the default button and Escape cancels.' not in _fm_doc,
             '4.45.0 W6: MAC-APP.md says what Tab reaches, what Return does in a sheet and in a box with several lines, and lists every shortcut and menu command the code has')


# 4.45.0 round 1: iPhone and shared
# The round-1 review findings in the iPhone app and in the code both apps share (ios-code.md,
# wcag-iphone.md, mac-rig.md). The pure rules (the spoken name, the bordered-button colours, where
# the focus lands in the quiz editor, the administration answers) are compiled and run here.
_fs = {p.name: p.read_text() for p in sorted((root / 'ios/Sources').glob('*.swift'))}
_fs_help = _fs['AccessibilityHelpers.swift']
_fs_quiz = _fs['ClientQuizzes.swift']
_fs_quizcode = re.sub(r'//[^\n]*', '', _fs_quiz)
_fs_admin = _fs['AdminViews.swift']
_fs_update = _fs['AdminUpdateView.swift']
_fs_admodel = _fs['AdminModel.swift']
_fs_docs = _fs['DocumentsAndHomework.swift']
_fs_edit = _fs['ClientEditSheet.swift']
_fs_clients = _fs['ClientsView.swift']
_fs_track = _fs['TrackDetailView.swift']


def _fs_presenters(text):
    """(line, modifier, the first line of the view it is put on) for every sheet, question, alert,
    file importer and preview in a Swift file, found by walking back over the modifier chain."""
    lines, out = text.split('\n'), []
    for i, line in enumerate(lines):
        m = re.match(r'^(\s*)\.(sheet|fullScreenCover|confirmationDialog|alert|fileImporter|fileExporter|quickLookPreview|popover)\(', line)
        if not m:
            continue
        depth, j, owner = len(m.group(1)), i - 1, ''
        while j >= 0:
            s = lines[j].strip()
            indent = len(lines[j]) - len(lines[j].lstrip())
            if not s or indent > depth or s.startswith('//') or s.startswith('#'):
                j -= 1
            elif s[0] in '.})':
                depth = min(depth, indent)
                j -= 1
            else:
                owner = s
                break
        out.append((i + 1, m.group(2), owner))
    return out


# IC-1, MR6: a modifier on a Section or a ForEach inside a List is given to every row, so a sheet
# put there was owned by a row and was built again (or closed) when that row was. Sheets opened
# from a list's section belong to the screen (ScreenSheets); questions and previews to their button.
_fs_all_presenters = [(name, line, kind, owner) for name, text in _fs.items() for line, kind, owner in _fs_presenters(text)]
_fs_row_owned = [p for p in _fs_all_presenters if re.match(r'(Section|HeadedSection|ForEach|ScopedForEach|ScopedIndexedForEach)\b', p[3])]
static_check(_fs_row_owned == [] and len(_fs_all_presenters) >= 150,
             '4.45.0 round 1 IC-1: no sheet, question, alert, file importer or preview is put on a Section or a ForEach of a list (%s)' % _fs_row_owned[:3])
_fs_sheets = _fs['ScreenSheets.swift']
static_check(_fs_sheets.count('.sheet(item:') == 1 and 'guard shown == nil else { return }' in _fs_sheets
             and '.environment(\\.screenSheets, sheets)' in _fs_sheets and 'onDismiss: { sheets.didClose() }' in _fs_sheets
             and '@StateObject private var sheets = ScreenSheets()' in _fs_sheets
             and _fs_clients.count('.screenSheets()') == 1 and _fs_track.count('.screenSheets()') == 1
             and all(_fs[name].count('@Environment(\\.screenSheets) private var sheets') == n and _fs[name].count('sheets?.open(') >= opens
                     for name, n, opens in (('ClientQuizzes.swift', 1, 1), ('DocumentsAndHomework.swift', 1, 2), ('ClientEditSheet.swift', 1, 2), ('ClientsView.swift', 1, 2)))
             and '.sheet(' not in between(_fs_quiz, 'struct PracticeQuizzesSection: View {', '// MARK: The sheet')
             and '.sheet(' not in between(_fs_docs, 'struct HomeworkSection: View {', 'private func homeworkSpoken(')
             and '.sectionLoad(id: reloadToken) { await load() }' in between(_fs_quiz, 'struct PracticeQuizzesSection: View {', '// MARK: The sheet'),
             '4.45.0 round 1 IC-1, MR6: the client record and the track screen own one sheet for their sections (practice quizzes, homework, tech assessments, after closure), so an open editor is not built again when its row is')

# WI1, WI7, MR1, W7, IP19: a control's spoken name is built once by one function.
static_check('static func of(_ title: String, help: String = "", error: String? = nil) -> String' in _fs_help
             and 'func helpInLabel(_ help: String, label: String? = nil, inputLabels: [String]? = nil) -> some View' in _fs_help
             and 'struct HelpedPicker<Selection: Hashable, Content: View>: View' in _fs_help and 'struct PickerTitle: View' in _fs_help
             and 'content.accessibilityLabel(SpokenLabel.of(spokenLabel, error: error))' in _fs_edit
             and sum(t.count('HelpedPicker(') for t in _fs.values()) >= 45
             and sum(len(re.findall(r'\.helpInLabel\([^\n]*, label: ', t)) for t in _fs.values()) >= 70
             # No picker takes its help or its error through its accessibility label any more.
             and not any(re.search(r'\n(\s*)(?:Picker|HelpedPicker)\([^\n]*\{\n(?:\1\s+[^\n]*\n)*\1\}\n\s*\.(?:helpInLabel|errorField)\(', t) for t in _fs.values())
             and not any(re.search(r'\n\s*Picker\([^\n]*\}\n\s*\.(?:helpInLabel|errorField)\(', t) for t in _fs.values()),
             '4.45.0 round 1 WI1, MR1: help and an error are put into a control\'s name once (SpokenLabel); a picker says them in its title (HelpedPicker), so its name and choice are not read twice and a switch gains no copy of its name')

# WI3, IP8: a bordered button's words at 7:1 on the button's own fill.
_fs_bordered = [(name, i + 1) for name, text in _fs.items() if name != 'AccessibilityHelpers.swift'
                for i, line in enumerate(text.split('\n')) if '.buttonStyle(.bordered)' in line
                and not any(k in ' '.join(text.split('\n')[max(0, i - 3):i + 4]) for k in ('destructive', '.tint(', 'borderedMenu'))]
static_check(_fs_bordered == [] and sum(t.count('.borderedButton()') for t in _fs.values()) >= 40
             and 'buttonStyle(AppBorderedButtonStyle())' in _fs_help and 'static func pick(brand: RGB, dark: Bool, atLeast: Double = 7) -> (tint: RGB, label: RGB)' in _fs_help,
             '4.45.0 round 1 WI3: every bordered button in the brand colour goes through borderedButton() (%s)' % _fs_bordered[:3])
# WI2: a list footer is drawn in the app's secondary text colour, not the system's grey.
_fs_footers = []
for _fs_name, _fs_text in _fs.items():
    for _fs_m in re.finditer(r'\} footer: \{', _fs_text):
        _fs_depth, _fs_end = 1, _fs_m.end()
        while _fs_depth:
            _fs_depth += {'{': 1, '}': -1}.get(_fs_text[_fs_end], 0)
            _fs_end += 1
        if 'Text(' in _fs_text[_fs_m.end():_fs_end] and 'secondaryText' not in _fs_text[_fs_m.end():_fs_end]:
            _fs_footers.append((_fs_name, _fs_text.count('\n', 0, _fs_m.start()) + 1))
static_check(_fs_footers == [], '4.45.0 round 1 WI2: every list footer with text sets Color.secondaryText (%s)' % _fs_footers[:3])

# MR2: a folded part of a form is a real button on the Mac.
static_check(sum(t.count('FoldedRows(show: ') for t in _fs.values()) == 4
             and [name for name, t in _fs.items() if 'DisclosureGroup' in re.sub(r'//[^\n]*', '', t)] == ['AccessibilityHelpers.swift', 'VoiceAssistant.swift']
             and 'Button(open.wrappedValue ? hide : show) { open.wrappedValue.toggle() }' in _fs_help
             and 'FoldedRows(show: "Show the text of the recording", hide: "Hide the text of the recording", isExpanded: $showingText)' in _fs['SessionRecording.swift']
             and 'FoldedRows(show: "Show the email as received", hide: "Hide the email as received")' in _fs['AuthorizationsView.swift'],
             '4.45.0 round 1 MR2: "Generate from messy notes", "More than one session", "Text of the recording" and "The email as received" are Show/Hide buttons on the Mac (a folded group in a form could not be opened there); the iPhone keeps its folded rows')

# The quiz editor and its lists (IC-4, IC-8, WI4, W5, MR4, WI6).
static_check(_fs_quizcode.count('.task(id: trackId) { [id = trackId] in await loadChoices(for: id) }') == 2
             and _fs_quizcode.count('guard !busy') >= 8
             and 'struct QuizLanding: Equatable' in _fs_quiz and 'A11y.announce(landing.words, queued: true)' in _fs_quizcode
             and '.focused($keys, equals:' in _fs_quizcode and '.accessibilityFocused($spoken, equals:' in _fs_quizcode
             and 'statusTakesFocus = true' in _fs_quizcode and 'QuizRules.notesHelp(available: choices.aiNotesAvailable, reason: choices.notesUnavailableReason' in _fs_quizcode
             and 'private enum CodingKeys: String, CodingKey { case quizzes, aiAvailable, limits, clientName }' in _fs_quiz and 'notesUnavailableReason' in _fs_quiz,
             '4.45.0 round 1 quizzes: the choices of a track are loaded for the track they were asked for, a second press does nothing while one is being sent, a moved or added question keeps the keyboard and VoiceOver on it, and the server\'s client name and notes reason are used')

# Administration (IC-2, IC-7, WI5, W11, WI10, WI11, MR7, MR8 and the server's round-1 answers).
static_check('@Published var asking: AdminConfirmedStep?' in _fs_update and 'confirmInstall' not in _fs_update and 'model.confirmRestore' not in _fs_update
             and 'asking = AdminUpdateRules.confirming(install: update, haveBackup: haveBackup)' in _fs_update
             and 'AdminUpdateRules.withdrawn(' in _fs_update and 'let body = confirmed.body' in _fs_update
             and 'api.noteAdminUpdateStarted(step: step, version: confirmed.version)' in _fs_update,
             '4.45.0 round 1 IC-2: Software update sends the version that was confirmed (kept from the question through the proof and a lock), and says so instead of installing when the server no longer offers it')
static_check('dropUnderLock()' in swift_func(_fs_admin, 'func lockChanged(_ nowLocked: Bool, api: API) {')
             and re.search(r'await ended\(AdminRules\.outcome\(answer, section: section, query: query\), p, api: api\)\n\s*//[^\n]*\n\s*dropUnderLock\(\)', _fs_admin)
             and 'guard locked, page != nil else { return }' in swift_func(_fs_admin, 'private func dropUnderLock() {')
             and 'if page != nil { restored += 1 }' in _fs_admin and '.onValueChange(of: model.restored) { _ in putBack(proxy) }' in _fs_admin
             and 'if locked { place.lock(order: model.groups.flatMap { $0.lines.map(\\.id) }) }' in _fs_admin
             and '.focused($keyLine, equals: line.id)' in _fs_admin and '.accessibilityFocused($spokenLine, equals: line.id)' in _fs_admin,
             '4.45.0 round 1 IC-7, WI5, W11: a save answered under the lock drops its page too, and after the unlock the section is read again with the keyboard, VoiceOver and the scroll position back on the row they were on')
static_check('actionButton(form, action, spoken: model.actionNames[line.id])' in _fs_admin and 'actionNames = AdminLayout.spokenActionNames(groups)' in _fs_admin
             and '.accessibilityLabel(AdminRules.choiceName(field: label, option: option.shown, help: option.help, error: error))' in _fs_admin
             and 'AdminRules.codeHint(kind: codeKind, emailSent: emailSent, minutes: codeMinutes)' in _fs_admin
             and 'let next = AdminRules.codeStep(reply: answer.reply, kind: codeKind)' in _fs_admin and 'note = next.note' in _fs_admin
             and 'case .stopped(let message):' in _fs_admin
             and not re.search(r'print\(|NSLog\(|os_log|Logger\(', re.sub(r'//[^\n]*', '', _fs_admin + _fs_update + _fs_admodel)),
             '4.45.0 round 1 administration: a repeated button is named with its heading, a several-choices switch with its field, the code box says how long the code works and whether a new one was emailed, a page that stopped part way is an error of its own, and nothing is logged')

# The smaller ones (WI9, the consent sentence, the signature buttons at the largest text, three older names).
static_check('There is a 30-day limit: an entry that has waited that long is removed from this phone.' in _fs['DashboardView.swift']
             and 'static let limitInConsent = "One recording can be up to 6 hours long; it stops by itself then and is kept."' in _fs['SessionRecording.swift']
             and 'One recording can be up to 6 hours long.' in (root / 'android/app/src/main/java/org/casemanagement/app/Recording.kt').read_text()
             and _fs['SignatureView.swift'].count('SignatureButtons(stacked: typeSize.isAccessibilitySize) {') == 2
             and '.accessibilityLabel("Type a request")' in _fs['VoiceAssistant.swift']
             and 'ParagraphField("Note (required)", text: $body_, lines: 5...12, caption: false)' in _fs_clients
             and 'if error == Self.nameMissing, !typedName.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty { error = nil }' in _fs_edit,
             '4.45.0 round 1: the 30-day sentence reads right, the recording limit is worded as on Android, Clear and Save signature stack at the accessibility text sizes, and the typed request, the note box and a corrected client name say what they are')

# The pure rules, run as written.
_fs_run = 'import Foundation\n' + swift_decl(_fs_help, 'enum SpokenLabel') + '\n' + swift_decl(_fs_help, 'enum BorderedColours') + '\n' \
    + swift_decl(_fs_quiz, 'struct QuizLanding: Equatable') + '\n' + r'''
func check(_ ok: Bool, _ label: String) { if !ok { print("FAIL: " + label); exit(1) }; print("PASS: " + label) }

// The spoken name.
check(SpokenLabel.of("Language of the quiz (required)") == "Language of the quiz (required)"
      && SpokenLabel.of("Level", help: "Chosen by you, never set from the score.") == "Level, Chosen by you, never set from the score."
      && SpokenLabel.of("Level", help: "  ", error: "Error: Choose a level.") == "Level, Error: Choose a level."
      && SpokenLabel.of("Level", help: "Asks first.", error: "Error: Choose a level.") == "Level, Asks first., Error: Choose a level."
      && SpokenLabel.of("Back", help: "Back") == "Back" && SpokenLabel.of("", help: "Only help") == "Only help",
      "a spoken name is the title, the help and the error, each once; an empty or repeated part is left out")
var grown = "Hands-free"
for _ in 0..<5 { grown = SpokenLabel.of("Hands-free", help: "Listens again after each reply.") }
check(grown == "Hands-free, Listens again after each reply.", "building a name again and again gives the same name (a switch gains no copy each time it changes)")
check(SpokenLabel.continuing("Due by Friday, October 3, 2027") == "due by Friday, October 3, 2027" && SpokenLabel.continuing("Not taken yet") == "not taken yet"
      && SpokenLabel.continuing("HIPAA training expires October 3, 2027") == "HIPAA training expires October 3, 2027" && SpokenLabel.continuing("") == "" && SpokenLabel.continuing("A") == "a",
      "a server sentence put after the app's own words has only its first letter made small: the month and weekday names the server writes out keep their capitals")

// A bordered button's colours, for any brand.
typealias RGB = BorderedColours.RGB
func hex(_ s: String) -> RGB {
    let v = Int(s, radix: 16)!
    return RGB(Double((v >> 16) & 255) / 255, Double((v >> 8) & 255) / 255, Double(v & 255) / 255)
}
check(abs(BorderedColours.contrast(.black, .white) - 21) < 0.001 && abs(BorderedColours.contrast(hex("1E3A8A"), .white) - 10.36) < 0.01,
      "the contrast ratio is WCAG's (black on white 21:1, the default brand on white 10.36:1)")
let brands = ["1E3A8A", "C2D0FB", "B91C1C", "FFD60A", "6B7280", "047857", "000000", "FFFFFF", "FF6A00", "7C3AED"]
var lowest = 21.0
for brand in brands {
    for dark in [false, true] {
        let picked = BorderedColours.pick(brand: hex(brand), dark: dark)
        lowest = min(lowest, BorderedColours.worst(label: picked.label, tint: picked.tint, dark: dark))
    }
}
check(lowest >= 7, "for ten brand colours, light and dark, the words are 7:1 or more on the button's fill over every backdrop (lowest \(lowest))")
let lightBrand = BorderedColours.pick(brand: hex("1E3A8A"), dark: false)
let darkBrand = BorderedColours.pick(brand: hex("C2D0FB"), dark: true)
check(lightBrand.tint == hex("1E3A8A") && BorderedColours.worst(label: hex("1E3A8A"), tint: hex("1E3A8A"), dark: false) < 7
      && darkBrand.label == hex("C2D0FB") && BorderedColours.worst(label: hex("C2D0FB"), tint: hex("C2D0FB"), dark: true) < 7,
      "the default brand failed 7:1 on its own fill in both appearances; the light fill keeps the brand tint and the dark words keep the brand colour")

// Where the focus lands after a question moves.
check(QuizLanding.spot(afterMoving: 1, by: -1, count: 3) == .down && QuizLanding.spot(afterMoving: 2, by: -1, count: 3) == .up
      && QuizLanding.spot(afterMoving: 1, by: 1, count: 3) == .up && QuizLanding.spot(afterMoving: 0, by: 1, count: 3) == .down
      && QuizLanding.spot(afterMoving: 0, by: 1, count: 2) == .up && QuizLanding.spot(afterMoving: 1, by: -1, count: 2) == .down,
      "after a move the focus stays on the same move button while the question still has it, else on its other one (the first has no up, the last no down)")
check(QuizLanding(uid: "a", spot: .up, words: "w", serial: 1) != QuizLanding(uid: "a", spot: .up, words: "w", serial: 2),
      "the same move twice is two landings")
'''
with tempfile.TemporaryDirectory(prefix='cms-r1shared-') as _fs_tmp:
    (Path(_fs_tmp) / 'main.swift').write_text(_fs_run)
    subprocess.run(['swiftc', '-module-cache-path', str(Path(_fs_tmp) / 'm'), str(Path(_fs_tmp) / 'main.swift'), '-o', str(Path(_fs_tmp) / 't')], check=True)
    _fs_ran = subprocess.run([str(Path(_fs_tmp) / 't')], capture_output=True, text=True)
    print(_fs_ran.stdout, end='')
    static_check(_fs_ran.returncode == 0 and _fs_ran.stdout.count('PASS: ') == 8
                 and '"To take: " + SpokenLabel.continuing(m["why"] as? String ?? "")' in _fs['TrainingView.swift']
                 and '"Needs your signature: " + SpokenLabel.continuing(a["why"] as? String ?? "")' in _fs['AgreementsView.swift']
                 and not any(re.search(r'\] as\? String \?\? ""\)\.lowercased\(\)', t) for t in _fs.values()),
                 '4.45.0 round 1: the spoken name, the bordered-button colours and the quiz editor\'s landing rule run as the app runs them; no screen makes a whole server sentence lower case')

# The quiz rules added in round 1, over the same Foundation-only part of ClientQuizzes.swift.
_fs_quizmodel = _fs_quiz[_fs_quiz.index('// MARK: - Models and rules (Foundation only)'):_fs_quiz.index('// MARK: - Screens')]
_fs_quizrun = 'import Foundation\n' + r'''
func check(_ ok: Bool, _ label: String) { if !ok { print("FAIL: " + label); exit(1) }; print("PASS: " + label) }
check(QuizRules.offered(serverSays: false, canClients: true, server445: true) == false
      && QuizRules.offered(serverSays: true, canClients: false, server445: false) == true
      && QuizRules.offered(serverSays: nil, canClients: true, server445: true) == true
      && QuizRules.offered(serverSays: nil, canClients: true, server445: false) == false
      && QuizRules.offered(serverSays: nil, canClients: false, server445: true) == false,
      "practice quizzes are offered as the server says (quizzes_enabled); a server that does not say is asked by permission and version")
check(QuizRules.notesHelp(available: true, reason: "Anything", redaction: false) == ""
      && QuizRules.notesHelp(available: false, reason: "Session notes are off for this track.", redaction: true) == "Session notes are off for this track."
      && QuizRules.notesHelp(available: false, reason: nil, redaction: false) == QuizRules.notesNeedRedaction
      && QuizRules.notesHelp(available: false, reason: "  ", redaction: true) == QuizRules.noNotesYet,
      "why session notes are not a choice is the server's own sentence where it sends one, else the app's reading of the settings")
'''
with tempfile.TemporaryDirectory(prefix='cms-r1quiz-') as _fs_tmp:
    (Path(_fs_tmp) / 'main.swift').write_text(_fs_quizrun)
    (Path(_fs_tmp) / 'QuizModel.swift').write_text('import Foundation\n' + _fs_quizmodel)
    subprocess.run(['swiftc', '-module-cache-path', str(Path(_fs_tmp) / 'm'), str(Path(_fs_tmp) / 'main.swift'), str(Path(_fs_tmp) / 'QuizModel.swift'),
                    '-o', str(Path(_fs_tmp) / 't')], check=True)
    _fs_ran = subprocess.run([str(Path(_fs_tmp) / 't')], capture_output=True, text=True)
    print(_fs_ran.stdout, end='')
    static_check(_fs_ran.returncode == 0 and _fs_ran.stdout.count('PASS: ') == 2, '4.45.0 round 1: the quiz rules for quizzes_enabled and notes_unavailable_reason run as written')

# The administration answers the server changed in round 1 (fix-admin.md, "What an app would notice").
_fs_adminrun = 'import Foundation\n' + r'''
func check(_ ok: Bool, _ label: String) { if !ok { print("FAIL: " + label); exit(1) }; print("PASS: " + label) }
func j(_ s: String) -> [String: Any] { (try! JSONSerialization.jsonObject(with: Data(s.utf8))) as! [String: Any] }
func answer(_ status: Int, _ s: String) -> AdminAnswer {
    let reply = j(s)
    return AdminAnswer(status: status, reply: reply, network: false, message: (reply["error"] as? String) ?? "")
}
func kind(_ o: AdminSaveOutcome) -> String {
    switch o {
    case .saved(let m, _, _, _): return "saved|\(m)"
    case .refused(let s, let e, _): return "refused|\(s)|\(e.count)"
    case .needsProof(let m, _): return "proof|\(m)"
    case .website(let m, _): return "website|\(m)"
    case .leave(let m): return "leave|\(m)"
    case .signedOut: return "signedOut"
    case .unknown: return "unknown"
    case .stopped(let m): return "stopped|\(m)"
    }
}
func out(_ status: Int, _ s: String) -> String { kind(AdminRules.outcome(answer(status, s), section: "settings", query: [:])) }

// 2. "Nothing was changed: …" is a refusal in the server's words, never "saved".
check(out(422, #"{"ok":false,"error":"Nothing was changed: that holiday is already on the list.","errors":{}}"#) == "refused|Nothing was changed: that holiday is already on the list.|0",
      "422 'Nothing was changed: …' is shown as the error it is, once, with no field marked")
// 4. A page that stopped part way.
check(out(500, #"{"ok":false,"error":"The page stopped with a server error before it finished. Read the section again to see what was saved."}"#)
        == "stopped|The page stopped with a server error before it finished. Read the section again to see what was saved."
      && out(500, #"{"ok":false}"#) == "stopped|" + AdminRules.stoppedPartWay
      && out(502, #"{}"#) == "unknown" && out(500, #"{"ok":false,"error":"x"}"#) != "refused|x|0",
      "a 500 with the server's own sentence is a step that stopped part way (its sentence, not 'no answer came'); a gateway's 5xx is still 'not known'")
// 6. Limits with a wait.
check(AdminRules.waitWords(seconds: 30) == "in about a minute" && AdminRules.waitWords(seconds: 61) == "in about 2 minutes" && AdminRules.waitWords(seconds: 840) == "in about 14 minutes",
      "a wait is said in whole minutes, rounded up")
check(AdminRules.withRetry("Too many test emails from this device.", reply: j(#"{"retry_after_seconds":840}"#)) == "Too many test emails from this device. Try again in about 14 minutes."
      && AdminRules.withRetry("The next one can be sent in about 14 minutes, at 3:42 pm.", reply: j(#"{"retry_after_seconds":840}"#)) == "The next one can be sent in about 14 minutes, at 3:42 pm."
      && AdminRules.withRetry("Refused.", reply: j(#"{}"#)) == "Refused." && AdminRules.withRetry("Refused.", reply: j(#"{"retry_after_seconds":0}"#)) == "Refused."
      && out(429, #"{"ok":false,"error":"Too many test emails from this device.","retry_after_seconds":120}"#) == "refused|Too many test emails from this device. Try again in about 2 minutes.|0",
      "429 with retry_after_seconds says when to try again, once: nothing is added to a sentence that already says it")
if case .close(let message, let signedOut) = AdminRules.proofFailure(answer(429, #"{"ok":false,"error":"Too many codes were asked for from this device.","retry_after_seconds":600}"#), step: "password", microsoft: false) {
    check(message == "Too many codes were asked for from this device. Try again in about 10 minutes." && !signedOut, "a limit on the proof steps closes the sheet with when to try again; the person stays signed in")
} else { check(false, "a limit on the proof steps closes the sheet") }
let sent = AdminRules.codeStep(reply: j(#"{"ok":true,"proved":false,"step":"code_required","code_kind":"email","email_sent":true,"code_expires_minutes":10,"message":"A 6-digit code was emailed to you."}"#), kind: "authenticator")
let notSent = AdminRules.codeStep(reply: j(#"{"ok":true,"proved":false,"step":"code_required","code_kind":"email","email_sent":false,"code_expires_minutes":7,"retry_after_seconds":900,"message":"No new code was sent: use the code already emailed to you."}"#), kind: "email")
let older = AdminRules.codeStep(reply: j(#"{"ok":true,"step":"code_required","code_kind":"email"}"#), kind: "email")
let app = AdminRules.codeStep(reply: j(#"{"ok":true,"step":"code_required","code_expires_minutes":5,"email_sent":false}"#), kind: "authenticator")
check(sent.kind == "email" && sent.emailSent && sent.minutes == 10 && sent.note == nil && sent.hint == "from the email just sent to you. It works for 10 minutes"
      && !notSent.emailSent && notSent.minutes == 7 && notSent.hint == "from the last email sent to you; no new one was sent. It works for 7 minutes"
      && notSent.note == "No new code was sent: use the code already emailed to you. The next one can be sent in about 15 minutes." && notSent.message == notSent.note
      && older.emailSent && older.minutes == nil && older.hint == "from the email just sent to you" && older.message == "Enter the 6-digit code to finish."
      && app.kind == "authenticator" && app.emailSent && app.hint == "from your authenticator app. Enter it within 5 minutes",
      "the code step says how long the code works (WI10) and, when no new email was sent, says so and keeps the server's sentence on screen with when the next can be sent")
check(AdminRules.codeHint(kind: "email") == "from the email just sent to you" && AdminRules.codeHint(kind: "authenticator") == "from your authenticator app"
      && AdminRules.codeHint(kind: "email", minutes: 1) == "from the email just sent to you. It works for about a minute",
      "the code hint is as before when the server gives no limit")

// 7. A table with no caption has no heading; an empty one still says so.
let page = parseAdminPage(j(#"""
{"ok":true,"section":"admin","query":{},"title":"Administration","messages":[],"blocks":[
 {"type":"heading","level":2,"text":"Holidays"},
 {"type":"table","caption":"","columns":["Day"],"rows":[]},
 {"type":"heading","level":2,"text":"Nightly Microsoft 365 switch-off"},
 {"type":"form","id":"f1","section":"admin","method":"post","query":{},"hidden":{},"fields":[{"type":"toggle","id":"off","name":"off","label":"Switch off at night","help":"","required":false,"on_value":"1","value":false}],"actions":[{"label":"Save","name":"save","value":"1","style":"primary"}]},
 {"type":"heading","level":2,"text":"Case note lock"},
 {"type":"form","id":"f2","section":"admin","method":"post","query":{},"hidden":{},"fields":[{"type":"number","id":"days","name":"days","label":"Days","help":"","required":false,"value":"7"}],"actions":[{"label":"Save","name":"save","value":"1","style":"primary"}]},
 {"type":"heading","level":2,"text":"Fiscal year"},
 {"type":"form","id":"f3","section":"admin","method":"post","query":{},"hidden":{},"fields":[{"type":"text","id":"m","name":"m","label":"First month","help":"","required":false,"value":"July"}],"actions":[{"label":"Save fiscal year","name":"save","value":"1","style":"primary"}]},
 {"type":"heading","level":2,"text":"Save"},
 {"type":"form","id":"f4","section":"admin","method":"post","query":{},"hidden":{},"fields":[],"actions":[{"label":"Save","name":"save","value":"1","style":"primary"},{"label":"Save","name":"again","value":"1","style":"default"}]}]}
"""#))
let groups = AdminLayout.groups(page)
let names = AdminLayout.spokenActionNames(groups)
let headings = groups.compactMap { $0.heading }
check(headings.first == "Holidays" && !headings.contains { $0.contains("(0)") }
      && groups[0].lines.contains { if case .empty = $0.kind { return true } else { return false } },
      "a table whose caption the server left out (it is under a heading of the same name) gets no '(count)' heading of its own, and an empty one still says nothing is listed")
check(Set(names.values) == ["Save: Nightly Microsoft 365 switch-off", "Save: Case note lock"] && names.count == 2,
      "a button whose label is used more than once on the page is spoken with its heading (MR7); one used once, one under a heading of the same words, and two still alike keep their label (\(names.values.sorted()))")

// MR8 and WI11.
check(AdminRules.helpSaysStored("A key is saved — leave blank to keep it. Stored in the private settings table and never shown again.")
      && AdminRules.helpSaysStored("A value is stored. Leave empty to keep it.") && !AdminRules.helpSaysStored("Stored in the private settings table.")
      && !AdminRules.helpSaysStored("Leave blank for none."),
      "a secret's own help that already says a value is kept and that an empty box keeps it is recognised")
check(AdminRules.choiceName(field: "Days the office is open (required)", option: "Monday", help: nil, error: nil) == "Days the office is open (required), Monday"
      && AdminRules.choiceName(field: "Reports", option: "Weekly", help: "Sent on Mondays", error: "Choose at least one.") == "Reports, Weekly, Sent on Mondays, Error: Choose at least one.",
      "a switch of a several-choices field is named with its field, then the option, its help and the field's error (WI11)")

// 5, 8 and IC-2: Software update.
let statusJSON = #"""
{"installed_version":"4.45.0","source":"github","one_button":true,"available_version":"4.45.1","available_notes":"",
 "last_checked":"today at 9:02 am",
 "package":{"version":"4.45.1","notes":"- line","website_files":212,"job_files":9,"files_removed":1,"kept":[],"problems":[],"can_install":true,"summary":"It replaces 212 website files."},
 "database":{"version":"4.45.0","needed":"4.45.0","upgrade_needed":false,"message":null},
 "backup":{"newest":"December 8, 2026 at 2:10 am","fresh":true,"message":"The newest database backup on the server was made December 8, 2026 at 2:10 am."},
 "interrupted":null,"installing":false,
 "job":{"state":"done","step":"install","from":"4.44.1","to":"4.45.0","finished_at":"2026-12-01T22:40:11-06:00","message":"Updated to version 4.45.0."},
 "minimum_app_build":null}
"""#
func update(_ change: (inout [String: Any]) -> Void = { _ in }) -> AdminUpdate {
    var u = j(statusJSON)
    change(&u)
    return parseAdminUpdate(u)!
}
let u = update()
check(u.availableNotes == "" && u.job?.state == "done" && u.job?.to == "4.45.0" && u.package?.version == "4.45.1",
      "empty available_notes (the package's own notes are shown instead) and a job record without `run` are read")
let confirmed = AdminUpdateRules.confirming(install: u, haveBackup: true)!
let newer = update { var p = $0["package"] as! [String: Any]; p["version"] = "4.45.2"; $0["package"] = p }
let gone = update { $0["package"] = NSNull() }
check(confirmed.step == "install" && confirmed.version == "4.45.1" && confirmed.haveBackup && confirmed.title == AdminUpdateRules.installTitle("4.45.1")
      && (confirmed.body["version"] as? String) == "4.45.1" && (confirmed.body["step"] as? String) == "install"
      && AdminUpdateRules.withdrawn(confirmed, now: u) == nil
      && AdminUpdateRules.withdrawn(confirmed, now: newer)?.contains("4.45.2") == true && AdminUpdateRules.withdrawn(confirmed, now: newer)?.contains("Nothing was installed") == true
      && AdminUpdateRules.withdrawn(confirmed, now: gone)?.contains("no longer downloaded") == true
      && AdminUpdateRules.confirming(install: gone, haveBackup: true) == nil && AdminUpdateRules.confirming(install: nil, haveBackup: true) == nil,
      "what is sent is built from what was confirmed: the version named in the question, and nothing when the server now offers another version or none (IC-2)")
let cut = AdminInterrupted(from: "4.45.0", to: "4.45.1", at: "today at 9:10 am")
let restore = AdminUpdateRules.confirming(restore: cut)
check(restore.step == "restore" && restore.version == "" && (restore.body["step"] as? String) == (AdminUpdateRules.restoreBody["step"] as? String)
      && restore.restoring == cut && AdminUpdateRules.withdrawn(restore, now: newer) != nil && restore.title == AdminUpdateRules.restoreTitle(cut),
      "a restore is confirmed and sent as its own step, for the interrupted install named in the question (round 2: not when nothing is waiting any more)")
'''
with tempfile.TemporaryDirectory(prefix='cms-r1admin-') as _fs_tmp:
    (Path(_fs_tmp) / 'main.swift').write_text(_fs_adminrun)
    (Path(_fs_tmp) / 'AdminModel.swift').write_text(_fs_admodel)
    subprocess.run(['swiftc', '-module-cache-path', str(Path(_fs_tmp) / 'm'), str(Path(_fs_tmp) / 'main.swift'), str(Path(_fs_tmp) / 'AdminModel.swift'),
                    '-o', str(Path(_fs_tmp) / 't')], check=True)
    _fs_ran = subprocess.run([str(Path(_fs_tmp) / 't')], capture_output=True, text=True)
    print(_fs_ran.stdout, end='')
    static_check(_fs_ran.returncode == 0 and _fs_ran.stdout.count('PASS: ') == 14,
                 '4.45.0 round 1 administration: the server\'s new answers (nothing changed, stopped part way, limits with a wait, no new code emailed, no caption, no notes, no run) and the confirmed update step are read as the app reads them')

# MR3 (fix-mac's note): a section header a screen builds itself takes the Mac's Text size: it sets
# a font of its own, or asks for macSectionHeading() (nothing on the iPhone, nothing at Standard).
_fs_plain_headers = []
for _fs_name, _fs_text in _fs.items():
    if _fs_name == 'MacNavigation.swift':
        continue
    for _fs_m in re.finditer(r'header: \{', _fs_text):
        _fs_depth, _fs_end = 1, _fs_m.end()
        while _fs_depth:
            _fs_depth += {'{': 1, '}': -1}.get(_fs_text[_fs_end], 0)
            _fs_end += 1
        _fs_block = _fs_text[_fs_m.end():_fs_end - 1]
        if re.match(r'\s*(?://[^\n]*\n\s*)*Text\(', _fs_block) and '.font(' not in _fs_block and '.macSectionHeading()' not in _fs_block:
            _fs_plain_headers.append((_fs_name, _fs_text.count('\n', 0, _fs_m.start()) + 1))
static_check(_fs_plain_headers == [] and sum(t.count('.macSectionHeading()') for n, t in _fs.items() if n != 'MacNavigation.swift') >= 14,
             '4.45.0 round 1 MR3: every section header written as a bare Text asks for the Mac heading size (%s)' % _fs_plain_headers[:3])

# 4.45.0 round 2: iPhone and Mac
# (.audit_work/release-4.45.0/r2/ios.md). Behaviour first: the pure rules are compiled and run as
# written, the release script's widget check is run against made-up app bundles, and the Mac's
# alert keys are sent to the real helper in a process that shows nothing. The text checks that
# follow pin where each rule is used.
import os
import plistlib
_r2 = {p.name: p.read_text() for p in sorted((root / 'ios/Sources').glob('*.swift'))}
_r2mac = {p.name: p.read_text() for p in sorted((root / 'ios/Mac').glob('*.swift'))}
_r2yml = (root / 'ios/project.yml').read_text()
_r2rel = (root / 'ios/mac-release.sh').read_text()
_r2ci = (root / '.github/workflows/ci.yml').read_text()
_r2keys = _r2mac['MacRowKeys.swift']
_r2quiz = _r2['ClientQuizzes.swift']
_r2upd = _r2['AdminUpdateView.swift']

# IOS2-3, 9, 10, 17: Software update's rules (AdminModel.swift, Foundation only), run.
_r2adminrun = 'import Foundation\n' + r'''
func check(_ ok: Bool, _ label: String) { if !ok { print("FAIL: " + label); exit(1) }; print("PASS: " + label) }
func j(_ s: String) -> [String: Any] { (try! JSONSerialization.jsonObject(with: Data(s.utf8))) as! [String: Any] }
let statusJSON = #"""
{"installed_version":"4.45.0","source":"github","one_button":true,"available_version":"4.45.1","available_notes":"",
 "last_checked":"today at 9:02 am",
 "package":{"version":"4.45.1","notes":"- line","website_files":212,"job_files":9,"files_removed":1,"kept":[],"problems":[],"can_install":true,"summary":"It replaces 212 website files."},
 "database":{"version":"4.45.0","needed":"4.45.0","upgrade_needed":false,"message":null},
 "backup":{"newest":"December 8, 2026 at 2:10 am","fresh":true,"message":"The newest database backup."},
 "interrupted":{"from":"4.45.0","to":"4.45.1","at":"today at 9:10 am"},"installing":false,"job":null,"minimum_app_build":null}
"""#
func update(_ change: (inout [String: Any]) -> Void = { _ in }) -> AdminUpdate {
    var u = j(statusJSON)
    change(&u)
    return parseAdminUpdate(u)!
}

// IOS2-3: a result that arrives while the app is locked.
var kept = AdminLockedResults()
let first = kept.arrived(.notice("Updated to version 4.45.1."), locked: true)
check(first == nil && kept.holding, "a Software update result that arrives while the app is locked is kept, not shown under the lock")
let second = kept.arrived(.failure("The install did not finish."), locked: true)
check(second == nil && kept.release() == .failure("The install did not finish.") && kept.release() == nil && !kept.holding,
      "after the unlock the kept result (the latest) is handed over once, and only once")
var unread = AdminLockedResults()
_ = unread.arrived(.notice("Updated to version 4.45.1."), locked: true)
check(unread.release(readFailure: "Could not reach the server.")
        == .failure("Updated to version 4.45.1. " + AdminUpdateRules.notReadAgain + " Could not reach the server.") && unread.release() == nil,
      "when the status cannot be read again after the unlock, the kept result is still said, first, in the one error message")
var fresh = AdminLockedResults()
_ = fresh.arrived(.notice("old"), locked: true)
check(fresh.arrived(.notice("new"), locked: false) == .notice("new") && !fresh.holding && fresh.release() == nil,
      "a result that arrives unlocked is shown at once and nothing older is said after it")

// IOS2-17: the proof id, and an answer to a request that carried an older one.
let older = String(repeating: "a", count: 64), newer = String(repeating: "b", count: 64)
let needsProof = AdminAnswer(status: 403, reply: ["ok": false, "proof_required": true], network: false, message: "")
let notProved = AdminAnswer(status: 200, reply: ["ok": true, "proof": ["proved": false]], network: false, message: "")
let signedOut = AdminAnswer(status: 401, reply: [:], network: false, message: "")
check(AdminRules.proofIdAfter(action: "admin_save", answer: needsProof, held: newer, carried: older) == newer
      && AdminRules.proofIdAfter(action: "admin_page", answer: notProved, held: newer, carried: older) == newer
      && AdminRules.proofIdAfter(action: "admin_save", answer: needsProof, held: older, carried: older) == nil
      && AdminRules.proofIdAfter(action: "admin_page", answer: notProved, held: older, carried: older) == nil
      && AdminRules.proofIdAfter(action: "admin_save", answer: needsProof, held: older) == nil
      && AdminRules.proofIdAfter(action: "admin_save", answer: signedOut, held: newer, carried: older) == nil
      && AdminRules.proofIdAfter(action: "admin_save", answer: needsProof, held: newer, carried: nil) == newer,
      "a slow \"nothing is proved\" answer to a request that carried an older proof id does not drop the newer one; about the id held it still does, and a 401 always does")

// IOS2-10: Restore is tied to what was confirmed, as Install is.
let stopped = update()
let cut = stopped.interrupted!
let restore = AdminUpdateRules.confirming(restore: cut)
let nothingWaiting = update { $0["interrupted"] = NSNull() }
let another = update { $0["interrupted"] = ["from": "4.44.1", "to": "4.45.1", "at": "today at 9:40 am"] }
let running = update { $0["installing"] = true }
check(restore.step == "restore" && restore.restoring == cut && stopped.canRestore && AdminUpdateRules.withdrawn(restore, now: stopped) == nil,
      "a confirmed restore is sent while the same interrupted install is still waiting")
check(AdminUpdateRules.withdrawn(restore, now: nothingWaiting)?.contains("Nothing was changed") == true
      && AdminUpdateRules.withdrawn(restore, now: another)?.contains("4.44.1") == true
      && AdminUpdateRules.withdrawn(restore, now: another)?.contains("Nothing was put back") == true
      && AdminUpdateRules.withdrawn(restore, now: running)?.contains("Nothing was sent") == true && !running.canRestore,
      "a confirmed restore is not sent when nothing is waiting any more, when what can be put back is another version's files, or while an install runs; each says nothing was done")
// IOS2-9: a confirmed step that could not be sent says so.
let install = AdminUpdateRules.confirming(install: stopped, haveBackup: true)!
check(AdminUpdateRules.notSent(install).hasPrefix("Nothing was sent") && AdminUpdateRules.notSent(install).contains(install.yes)
      && AdminUpdateRules.notSent(restore).contains(AdminUpdateRules.restoreYes),
      "a confirmed step that could not be sent yet says nothing was sent and names the button to press again")
'''
with tempfile.TemporaryDirectory(prefix='cms-r2admin-') as _r2tmp:
    (Path(_r2tmp) / 'main.swift').write_text(_r2adminrun)
    (Path(_r2tmp) / 'AdminModel.swift').write_text(_r2['AdminModel.swift'])
    subprocess.run(['swiftc', '-module-cache-path', str(Path(_r2tmp) / 'm'), str(Path(_r2tmp) / 'main.swift'), str(Path(_r2tmp) / 'AdminModel.swift'),
                    '-o', str(Path(_r2tmp) / 't')], check=True)
    _r2ran = subprocess.run([str(Path(_r2tmp) / 't')], capture_output=True, text=True)
    print(_r2ran.stdout, end='')
    static_check(_r2ran.returncode == 0 and _r2ran.stdout.count('PASS: ') == 8,
                 '4.45.0 round 2 Software update: a result that arrives under the lock is kept and said once after the unlock (IOS2-3), Restore is tied to what was confirmed (IOS2-10), a step that could not be sent says so (IOS2-9), and a newer proof id survives a slow answer about an older one (IOS2-17), compiled and run')

# IOS2-4, 15: the practice quiz's rules (the Foundation-only part of ClientQuizzes.swift), run.
_r2quizmodel = _r2quiz[_r2quiz.index('// MARK: - Models and rules (Foundation only)'):_r2quiz.index('// MARK: - Screens')]
_r2quizrun = 'import Foundation\n' + r'''
func check(_ ok: Bool, _ label: String) { if !ok { print("FAIL: " + label); exit(1) }; print("PASS: " + label) }
check(QuizRules.assignStep(unanswered: false, hasChanges: false) == .saveThenAssign && QuizRules.assignStep(unanswered: false, hasChanges: true) == .saveThenAssign,
      "Save and assign saves first, then assigns, as on the website")
check(QuizRules.assignStep(unanswered: true, hasChanges: false) == .assignAgain,
      "after an assign that got no answer, pressing it again with nothing changed sends the assign again (its kept retry key), without a save the server would refuse")
check(QuizRules.assignStep(unanswered: true, hasChanges: true) == .checkFirst
      && QuizRules.assignStep(afterCheck: true) == .saveThenAssign && QuizRules.assignStep(afterCheck: false) == .assignAgain,
      "with changes made since, the server is asked first: still a draft, save then assign; already assigned, the repeat is sent for its answer")
let said = [QuizRules.assignUnknown, QuizRules.assignStillUnknown, QuizRules.assignedByEarlierTry("Dana Lee"), QuizRules.changesAfterAssign,
            QuizRules.regenerateUnknown(2, timedOut: false), QuizRules.regenerateUnknown(2, timedOut: true), QuizRules.aiDraftTimedOut]
check(said.allSatisfy { !$0.lowercased().contains("copy") } && !QuizRules.assignUnknown.contains("was not assigned")
      && QuizRules.assignUnknown.contains("isn’t known whether the quiz was assigned") && QuizRules.assignUnknown.contains("not given it twice")
      && QuizRules.assignedByEarlierTry("Dana Lee").contains("was assigned by your earlier try") && QuizRules.assignedByEarlierTry("Dana Lee").contains("Save and assign to"),
      "a lost reply to Save and assign says it is not known whether the quiz was assigned and how to find out; nothing tells the person to copy the quiz")
check(QuizRules.regenerateUnknown(3, timedOut: true).contains("question 3") && QuizRules.regenerateUnknown(3, timedOut: true).contains("not drafted a second time")
      && QuizRules.regenerateUnknown(3, timedOut: true).contains("longer than this app waits") && QuizRules.regenerateUnknown(3, timedOut: false).contains("No answer came")
      && QuizRules.aiDraftTimedOut.contains("not drafted a second time"),
      "an AI draft that got no answer, or that the app stopped waiting for, says it is not known, and that trying again does not draft twice")
'''
with tempfile.TemporaryDirectory(prefix='cms-r2quiz-') as _r2tmp:
    (Path(_r2tmp) / 'main.swift').write_text(_r2quizrun)
    (Path(_r2tmp) / 'Quiz.swift').write_text('import Foundation\n' + _r2quizmodel)
    subprocess.run(['swiftc', '-module-cache-path', str(Path(_r2tmp) / 'm'), str(Path(_r2tmp) / 'main.swift'), str(Path(_r2tmp) / 'Quiz.swift'),
                    '-o', str(Path(_r2tmp) / 't')], check=True)
    _r2ran = subprocess.run([str(Path(_r2tmp) / 't')], capture_output=True, text=True)
    print(_r2ran.stdout, end='')
    static_check(_r2ran.returncode == 0 and _r2ran.stdout.count('PASS: ') == 5,
                 '4.45.0 round 2 quizzes: what Save and assign does after a lost reply, and what is said, compiled and run (IOS2-4, IOS2-15)')

# IOS2-4, 5, 13, 14, 15: where the quiz screens use those rules.
_r2assign = swift_func(_r2quiz, 'private func assign() async {')
_r2save = swift_func(_r2quiz, 'private func save(knownDraft: Bool = false) async -> String? {')
_r2regen = swift_func(_r2quiz, 'private func regenerate(_ uid: String) async {')
static_check('var step = QuizRules.assignStep(unanswered: assignUnanswered && quiz != nil, hasChanges: hasChanges)' in _r2assign
             and 'if step == .saveThenAssign {\n            guard await save(knownDraft: true) != nil else { return }\n        }' in _r2assign
             and _r2assign.index('if step == .saveThenAssign {') < _r2assign.index('body["idem_key"] = assignIdem.key(for: body)') < _r2assign.index('api.call("assign_quiz"')
             and 'assignIdem.failed(error)\n            // No answer, or the server is still working on the first try: not known.\n            assignUnanswered = IdemKey.keeps(error)' in _r2assign
             and _r2assign.index('showFormError(QuizRules.assignUnknown, in: &self.error)\n                return') < _r2assign.index('QuizRules.savedNotAssigned')
             and 'now.quiz.status == "Assigned"' in _r2assign and 'showFormError(QuizRules.assignStillUnknown, in: &error)' in _r2assign
             and 'if assignUnanswered, !knownDraft, let id = quiz?.id' in _r2save and 'showFormError(QuizRules.assignedByEarlierTry(clientName), in: &error)' in _r2save
             and _r2save.index('QuizRules.assignedByEarlierTry') < _r2save.index('api.call("save_quiz"')
             and 'Copy it' not in _r2quiz and 'copy it' not in _r2quiz,
             '4.45.0 round 2 IOS2-4: after an assign that got no answer the retry goes to assign_quiz with the kept key (no save in between that the server would refuse), a save asks the server first whether the quiz is still a draft, and the app never advises copying the quiz')
static_check('let again = form.questions[place].serverId > 0 && regenerateUnanswered == form.questions[place].serverId && !hasChanges' in _r2regen
             and 'if !again {\n            guard await save() != nil else { return }\n        }' in _r2regen
             and 'let unknown = quizDraftFailed(error, &regenerateIdem)' in _r2regen and 'regenerateUnanswered = unknown ? questionId : nil' in _r2regen
             and 'if API.isAITimeout(error) { return true }\n    idem.failed(error)\n    return IdemKey.keeps(error)' in _r2quiz
             and '_ = quizDraftFailed(error, &idem)' in _r2quiz
             and 'static func isAITimeout(_ error: Error) -> Bool {' in _r2['API.swift']
             and 'private static let aiTimedOut = APIError.server(aiTimedOutMessage)' in _r2['API.swift'],
             '4.45.0 round 2 IOS2-4, IOS2-15: a question drafted again, and a new AI draft, keep their retry key when no answer came and when the app itself stopped waiting, so the retry is recognised and nothing is drafted twice')
_r2notice = swift_decl(_r2quiz, 'private struct QuizNotice: View')
static_check(_r2quiz.count('QuizNotice(text: notice, takesFocus: !noticeTaken) { noticeTaken = true }') == 2
             and 'QuizNotice(text: notice, takesFocus: true)' not in _r2quiz
             and '.onValueChange(of: status != nil || error != nil) { shown in if shown { noticeTaken = true } }' in _r2quiz
             and 'guard !Task.isCancelled else { return }\n                focused = true\n                taken()' in _r2notice,
             '4.45.0 round 2 IOS2-5: the notice a quiz screen opens with takes VoiceOver once; when it comes back after a later result or error it is shown but does not take VoiceOver from the error being read')
_r2land = swift_func(_r2quiz, 'private func land(on spot: QuizLanding.Spot) async {') if 'private func land(on spot: QuizLanding.Spot) async {' in _r2quiz else _r2quiz
static_check('guard !Task.isCancelled else { return }\n        A11y.announce(landing.words, queued: true)' in _r2land and 'landed(landing)' in _r2land
             and 'landed: { done in if landing == done { landing = nil } })' in _r2quiz and 'var landed: (QuizLanding) -> Void = { _ in }' in _r2quiz,
             '4.45.0 round 2 IOS2-13: a second move of a question soon after the first keeps its own focus and words (the first move\'s task stops, and clears only its own landing)')
static_check(_r2save.index('status = nil') < _r2save.index('if typed.refuses(&error) { return nil }')
             and all('status = nil\n        error = nil' in swift_func(_r2quiz, sig) for sig in (
                 'private func change(_ action: String, done: String) async {', 'private func recordCompetency() async {', 'private func copy() async {')),
             '4.45.0 round 2 IOS2-14: an older result is taken down when a new save, close, reopen, copy or competency level starts, so it never stands above the new error')

# IOS2-3, 8, 9, 10, 16, 17: where the Software update screen uses its rules.
static_check('var results = AdminLockedResults()' in _r2upd and _r2upd.count('results.arrived(') == 2 and 'await load(api, afterUnlock: true)' in _r2upd
             and 'if afterUnlock { releaseHeld() }' in _r2upd and 'releaseHeld(readFailure:' in _r2upd and 'if errorSerial == errorsBefore' in _r2upd
             and 'dropped || results.holding' in _r2upd,
             '4.45.0 round 2 IOS2-3: the Software update screen keeps a result that arrives under the lock, reads the status again after the unlock without wiping it, and then shows and says it once')
static_check('if !closed { fail(AdminUpdateRules.notSent(confirmed)) }' in _r2upd
             and 'if let u = update, let why = AdminUpdateRules.withdrawn(confirmed, now: u) {' in _r2upd
             and 'guard idle, let u = update, u.canRestore, let cut = u.interrupted else { return }' in _r2upd
             and 'if let cut = u.interrupted, u.canRestore' in _r2upd and re.search(r'if Task\.isCancelled, !answer\.ok \{\s*shown = false\s*return\s*\}', _r2upd)
             and 'gone = true' in swift_func(_r2upd, 'func left() {') and 'gone = false' in _r2upd and 'if gone { return }' in _r2upd
             and 'let carried = adminProofId' in _r2['AdminAPI.swift']
             and _r2['AdminAPI.swift'].index('let carried = adminProofId') < _r2['AdminAPI.swift'].index('request.setValue(proof, forHTTPHeaderField: "X-Admin-Proof")'),
             '4.45.0 round 2 IOS2-8, 9, 10, 16, 17: a step that cannot be sent says so, Restore is offered and sent only while it can be done, a screen that was left reports on the next visit, a cancelled read is not shown as a failure, and the proof id a request carried is remembered')

# IOS2-2: the Mac widget's version comes from build settings shared with the Mac app (one more
# place would be a fourth literal: the count stays 3), and the release script refuses a mismatch.
def _r2target(name):
    """One target of project.yml: from its name to the next target (or the end)."""
    targets = _r2yml[_r2yml.index('\ntargets:\n'):]
    rest = targets[targets.index('\n  %s:\n' % name) + 1:]
    following = re.search(r'\n {0,2}\S', rest)
    return rest[:following.start()] if following else rest
_r2macapp, _r2macwidget = _r2target('CaseManagementMac'), _r2target('CaseManagementMacWidget')
_r2pbx = (root / 'ios/CaseManagement.xcodeproj/project.pbxproj').read_text()
_r2widgetplist = plistlib.loads((root / 'ios/MacWidget/Info.plist').read_bytes())
static_check(re.search(r'\nsettingGroups:\n  macVersion:\n    MARKETING_VERSION: "4\.49\.1"\n    CURRENT_PROJECT_VERSION: "87"\n', _r2yml)
             and 'groups: [macVersion]' in _r2macapp and 'groups: [macVersion]' in _r2macwidget
             and 'MARKETING_VERSION:' not in _r2macapp and 'MARKETING_VERSION:' not in _r2macwidget
             and 'CFBundleShortVersionString: $(MARKETING_VERSION)' in _r2macwidget and 'CFBundleVersion: $(CURRENT_PROJECT_VERSION)' in _r2macwidget
             and 'postBuildScripts' not in _r2macwidget and 'PlistBuddy' not in _r2yml
             and _r2yml.count('MARKETING_VERSION: "4.49.1"') == 3 and _r2yml.count('CURRENT_PROJECT_VERSION: "87"') == 3,
             '4.45.0 round 2 IOS2-2: the Mac app and its widget take one version setting group, the widget\'s Info.plist is filled from build settings (no script writes into the built widget), and the version is still written in three places')
static_check(_r2pbx.count('MARKETING_VERSION = 4.49.1;') == 8 and _r2pbx.count('CURRENT_PROJECT_VERSION = 87;') == 8
             and not re.search(r'MARKETING_VERSION = (?!4\.49\.1;)', _r2pbx) and not re.search(r'CURRENT_PROJECT_VERSION = (?!87;)', _r2pbx)
             and _r2widgetplist.get('CFBundleShortVersionString') == '$(MARKETING_VERSION)' and _r2widgetplist.get('CFBundleVersion') == '$(CURRENT_PROJECT_VERSION)'
             and 'Version as the Mac app' not in _r2pbx
             and all(name in _r2pbx for name in list(_r2) + list(_r2mac)),
             '4.45.0 round 2 IOS2-2, IOS2-7: the generated Xcode project gives all four targets (the two apps and their widgets) version 4.49.1 (87) in both configurations, has no script that stamps the widget, and lists every Swift file of ios/Sources and ios/Mac')
_r2check = _r2rel[_r2rel.index('plist_value() {'):_r2rel.index('# Asks a yes/no question')]
with tempfile.TemporaryDirectory(prefix='cms-r2widget-') as _r2tmp:
    def _r2bundle(name, app, widget):
        base = Path(_r2tmp) / name / 'Case.app' / 'Contents'
        (base / 'PlugIns/CaseManagementMacWidget.appex/Contents').mkdir(parents=True)
        (base / 'Info.plist').write_bytes(plistlib.dumps({'CFBundleShortVersionString': app[0], 'CFBundleVersion': app[1]}))
        if widget is not None:
            (base / 'PlugIns/CaseManagementMacWidget.appex/Contents/Info.plist').write_bytes(
                plistlib.dumps({'CFBundleShortVersionString': widget[0], 'CFBundleVersion': widget[1]}))
        return str(base.parent)
    def _r2widget_check(app):
        script = 'stop() { printf \'%s\\n\' "$1" >&2; exit 1; }\n' + _r2check + '\ncheck_widget_version "$1" "built app"\necho CHECKED\n'
        return subprocess.run(['bash', '-c', script, 'check', app], capture_output=True, text=True)
    _r2same = _r2widget_check(_r2bundle('same', ('4.45.0', '77'), ('4.45.0', '77')))
    _r2oldv = _r2widget_check(_r2bundle('oldversion', ('4.45.0', '77'), ('4.44.1', '77')))
    _r2oldb = _r2widget_check(_r2bundle('oldbuild', ('4.45.0', '77'), ('4.45.0', '76')))
    _r2none = _r2widget_check(_r2bundle('unstamped', ('4.45.0', '77'), None))
    static_check(_r2same.returncode == 0 and _r2same.stdout.strip() == 'CHECKED'
                 and _r2oldv.returncode == 1 and 'CHECKED' not in _r2oldv.stdout and 'version 4.44.1 (build 77)' in _r2oldv.stderr
                 and 'the app is version 4.45.0 (build 77)' in _r2oldv.stderr and 'Nothing was sent to Apple' in _r2oldv.stderr
                 and _r2oldb.returncode == 1 and 'version 4.45.0 (build 76)' in _r2oldb.stderr
                 and _r2none.returncode == 1 and 'version none (build none)' in _r2none.stderr,
                 '4.45.0 round 2 IOS2-2: mac-release.sh\'s widget check, run against made-up apps: the same version and build pass; another version, another build or a widget with none stop the release with a sentence naming both')
static_check(_r2rel.index('-allowProvisioningUpdates archive') < _r2rel.index('check_widget_version "$ARCHIVED" "built app"') < _r2rel.index('xcodebuild -exportArchive')
             and _r2rel.index('check_widget_version "$APP" "signed app"') < _r2rel.index('xcrun notarytool submit'),
             '4.45.0 round 2 IOS2-2: the release script checks the widget\'s version in the built app before it is exported and signed, and again in the signed app before anything is sent to Apple')

# IOS2-1, IOS2-6 and the text boxes in rows: the Mac's row keys. What they do is run for real by
# tests/mac_rowkeys_probe (its own step in ci.yml, on a Mac with VoiceOver off); here, where they
# are wired.
_r2enter = swift_func(_r2keys, 'private static func enter(_ list: NSTableView, _ event: NSEvent) -> NSEvent? {')
_r2handle = swift_func(_r2keys, 'static func handle(_ event: NSEvent) -> NSEvent? {')
_r2probe = (root / 'tests/mac_rowkeys_probe/Probe.swift').read_text()
_r2runsh = (root / 'tests/mac_rowkeys_probe/run.sh').read_text()
_r2iosjob = _r2ci[_r2ci.index('\n  ios:'):]
static_check('func rowControlsPublished() -> some View { modifier(RowControlsPublished()) }' in _r2keys
             and 'if MacRowKeys.publishes(voiceOver: voiceOver) { enabled = true }' in _r2keys
             and 'nonisolated static func publishes(voiceOver: Bool) -> Bool { !voiceOver }' in _r2keys
             and 'environment(\\.accessibilityEnabled, true)' not in _r2keys
             and re.search(r'RootView\(\)[^}]*?\.rowControlsPublished\(\)', _r2mac['MacApp.swift'], re.S)
             and _r2keys.count('asked.add(list)') == 1 and 'asked.add(list)' in _r2enter
             and 'asked' not in swift_func(_r2keys, 'private static func startRow(_ list: NSTableView) -> (row: Int, index: Int)? {')
             and 'guard !asked.contains(list), list.rows(in: list.visibleRect).length > 0, !published(list) else { return event }' in _r2enter
             and 'if !Task.isCancelled, pending?.list === list { settle() }' in _r2enter
             and 'passing = true\n        pass(waiting.event)\n        passing = false' in _r2keys
             and 'CGEvent' not in _r2keys and '.post(' not in _r2keys and 'postEvent' not in _r2keys,
             '4.45.0 round 2 IOS2-1: the Mac window asks SwiftUI to build its rows\' accessibility elements itself (no assistive app needed), a list is asked again once after the Tab and not marked as asked before that, and a Tab that found nothing is handed on as the same key press: never posted, never lost')
static_check('if event.isARepeat, heldKey == event.keyCode { return nil }' in _r2handle and 'if !event.isARepeat { heldKey = nil }' in _r2handle
             and 'if !event.isARepeat {\n                heldKey = event.keyCode\n                press()\n            }\n            return nil' in _r2handle,
             '4.45.0 round 2 IOS2-6: holding Space or Return on a row\'s control presses it once; the key\'s repeats press nothing, there or wherever the keyboard went')
static_check('if let field = editedField(window.firstResponder), let list = enclosingList(field) {' in _r2handle
             and 'guard event.keyCode == 48 else { return event }' in _r2handle
             and 'if editor.hasMarkedText() { return nil }' in _r2keys
             and 'guard field.isEditable, field.isEnabled, field.acceptsFirstResponder' in _r2keys
             and 'guard found[index].field == nil else { end(forget: false); return }' in _r2keys
             and 'let before = window.firstResponder\n        window.selectKeyView(following: list)' in _r2keys,
             '4.45.0 round 2 (older finding): a text box in a Mac list row is a keyboard stop: Tab puts the cursor in it, Tab and Shift-Tab move on from it, every other key stays the box\'s own (also while an input method is composing), and leaving the list works when AppKit has not worked out the Tab order yet')
static_check(os.access(root / 'tests/mac_rowkeys_probe/run.sh', os.X_OK)
             and '"$here/Probe.swift" "$root/ios/Mac/MacRowKeys.swift"' in _r2runsh and 'PROBE_UNSERVED=1' in _r2runsh
             and 'MacRowKeys.handle(' in _r2probe and 'enum MacRowKeys' not in _r2probe
             and 'CGEvent' not in _r2probe and '.post(' not in _r2probe and 'postEvent' not in _r2probe and 'activate(' not in _r2probe
             and 'guard app.activationPolicy() == .prohibited else {' in _r2probe and 'window.setFrameOrigin(NSPoint(x: -30000, y: -30000))' in _r2probe
             and 'override var canBecomeKey: Bool { false }' in _r2probe and 'makeKey' not in _r2probe and 'orderFront' not in _r2probe
             and 'print("VoiceOver: off")' in _r2probe and 'let label = "VoiceOver off: the case this test is for"' in _r2probe
             and 'voiceOverRunning = {' not in _r2probe
             and _r2iosjob.index('-scheme CaseManagementMac') < _r2iosjob.index('run: bash tests/mac_rowkeys_probe/run.sh'),
             '4.45.0 round 2 IOS2-1: tests/mac_rowkeys_probe compiles the app\'s own MacRowKeys.swift (no copy), sends keys only to its own entry point, cannot be activated, keeps its window off every screen, tests only the case with VoiceOver off, and runs in the iOS job after the Mac build')
_r2guide = (root / 'MAC-APP.md').read_text()
static_check("It is checked by an automated test on GitHub's Mac with VoiceOver off (`tests/mac_rowkeys_probe`, part of every build there), not by a person, and that test is never run on a person's own Mac." in _r2guide
             and 'It was checked by' not in _r2guide and 'Checked by the same automated test' not in _r2guide
             and 'the key press is passed on to macOS, never lost' in _r2guide and 'Holding Space or Return down presses the control once.' in _r2guide
             and 'A text box inside a list row' in _r2guide and 'Command-D discards' in _r2guide,
             '4.45.0 round 2 IOS2-1: MAC-APP.md says how Tab into a row\'s controls is checked (by an automated test on GitHub\'s Mac, not by a person; nothing is claimed as already done) and what Tab does when no control is found')

# IOS2-11: the question on a sheet's own screens. The real helper, given the alert the app
# builds, and the keys sent to that alert's window. Nothing is shown: the alert is never opened
# and the program is never launched as an app.
_r2alertrun = r'''
import AppKit
final class Recorder: NSObject {
    var log: [String] = []
    @objc func keep(_ sender: Any?) { log.append("keep") }
    @objc func discard(_ sender: Any?) { log.append("discard") }
}
@MainActor func key(_ characters: String, _ code: UInt16, _ flags: NSEvent.ModifierFlags = [], _ window: NSWindow) -> NSEvent {
    NSEvent.keyEvent(with: .keyDown, location: .zero, modifierFlags: flags, timestamp: ProcessInfo.processInfo.systemUptime,
                     windowNumber: window.windowNumber, context: nil, characters: characters, charactersIgnoringModifiers: characters,
                     isARepeat: false, keyCode: code)!
}
func buttons(_ element: Any, _ depth: Int, _ found: inout [String]) {
    guard depth < 8, let object = element as? NSObject, let ax = object as? NSAccessibilityProtocol else { return }
    if ax.accessibilityRole() == .button, ax.isAccessibilityElement() {
        found.append((object as? NSButton)?.title ?? (object as? NSButtonCell)?.title ?? "?")
    }
    for child in ax.accessibilityChildren() ?? [] { buttons(child, depth + 1, &found) }
}
@main struct Main {
    static func main() {
        MainActor.assumeIsolated {
            func check(_ ok: Bool, _ label: String) { if !ok { print("FAIL: " + label); exit(1) }; print("PASS: " + label) }
            _ = NSApplication.shared
            let recorder = Recorder()
            let alert = NSAlert()
            alert.messageText = "Leave without saving your changes to this note?"
            alert.informativeText = "To keep them, choose Keep editing, then save. Return or Escape keeps editing. Command-D discards."
            let keep = alert.addButton(withTitle: "Keep editing")
            let discard = alert.addButton(withTitle: "Discard changes")
            discard.hasDestructiveAction = true
            MacAlertKeys.give(alert, safe: keep, other: discard)
            keep.target = recorder; keep.action = #selector(Recorder.keep(_:))
            discard.target = recorder; discard.action = #selector(Recorder.discard(_:))
            let window = alert.window
            func sent(_ event: NSEvent) -> [String] { recorder.log = []; window.sendEvent(event); return recorder.log }
            check(sent(key("\u{1b}", 53, [], window)) == ["keep"], "Escape at the question keeps editing")
            check(sent(key("\r", 36, [], window)) == ["keep"], "Return at the question still keeps editing")
            check(sent(key("d", 2, [.command], window)) == ["discard"], "Command-D at the question discards the changes")
            check(sent(key("d", 2, [], window)) == [] && sent(key(" ", 49, [], window)) == [], "a plain letter or Space answers nothing")
            var found: [String] = []
            buttons(window, 0, &found)
            check(found.sorted() == ["Discard changes", "Keep editing"], "VoiceOver finds the same two buttons and no third")
            // A question that also offers to save (three answers).
            let alert3 = NSAlert()
            alert3.messageText = "Your changes to this assessment are not saved yet."
            alert3.informativeText = "Return or Escape keeps editing. Command-S saves. Command-D discards."
            let keep3 = alert3.addButton(withTitle: "Keep editing")
            let save3 = alert3.addButton(withTitle: "Save, then go back")
            let discard3 = alert3.addButton(withTitle: "Discard changes")
            discard3.hasDestructiveAction = true
            MacAlertKeys.give(alert3, safe: keep3, other: discard3, save: save3)
            final class Recorder3: NSObject {
                var log: [String] = []
                @objc func save(_ sender: Any?) { log.append("save") }
            }
            let recorder3 = Recorder3()
            keep3.target = recorder; keep3.action = #selector(Recorder.keep(_:))
            discard3.target = recorder; discard3.action = #selector(Recorder.discard(_:))
            save3.target = recorder3; save3.action = #selector(Recorder3.save(_:))
            let window3 = alert3.window
            func sent3(_ event: NSEvent) -> [String] { recorder.log = []; recorder3.log = []; window3.sendEvent(event); return recorder.log + recorder3.log }
            check(sent3(key("s", 1, [.command], window3)) == ["save"] && sent3(key("d", 2, [.command], window3)) == ["discard"]
                  && sent3(key("\u{1b}", 53, [], window3)) == ["keep"] && sent3(key("\r", 36, [], window3)) == ["keep"]
                  && sent3(key("s", 1, [], window3)) == [],
                  "with a third answer: Command-S saves, Command-D discards, Escape and Return keep editing")
            check(!window.isVisible && !window3.isVisible && !NSApp.isActive, "nothing was shown")
        }
    }
}
'''
# This program makes an AppKit application object and an alert (never shown). It runs ONLY on
# GitHub's test Mac (GITHUB_ACTIONS is "true" and VoiceOver is not running). It never runs on a
# person's own Mac, whatever else is set: a blind person's screen reader must never be put at
# risk by a test, and "VoiceOver is not running" cannot be trusted there (it may be restarting).
_r2voiceover = subprocess.run(['pgrep', '-x', 'VoiceOver'], capture_output=True).returncode == 0
if os.environ.get('GITHUB_ACTIONS') != 'true' or _r2voiceover:
    print('SKIPPED: the "Leave without saving" key test makes an AppKit alert; it runs only on GitHub\'s test Mac')
else:
  with tempfile.TemporaryDirectory(prefix='cms-r2alert-') as _r2tmp:
      (Path(_r2tmp) / 'Main.swift').write_text(_r2alertrun)
      (Path(_r2tmp) / 'MacAlertKeys.swift').write_text(_r2mac['MacAlertKeys.swift'])
      subprocess.run(['swiftc', '-module-cache-path', str(Path(_r2tmp) / 'm'), '-parse-as-library', str(Path(_r2tmp) / 'Main.swift'),
                      str(Path(_r2tmp) / 'MacAlertKeys.swift'), '-o', str(Path(_r2tmp) / 't')], check=True)
      _r2ran = subprocess.run([str(Path(_r2tmp) / 't')], capture_output=True, text=True, timeout=60)
      print(_r2ran.stdout, end='')
      static_check(_r2ran.returncode == 0 and _r2ran.stdout.count('PASS: ') == 7,
                   '4.45.0 round 2 IOS2-11: the "Leave without saving" question on a sheet\'s own screens, with the app\'s own key helper: Escape and Return keep editing, Command-D discards, and no extra button is added for VoiceOver (compiled and run, nothing shown)')
_r2unsaved = between(_r2['MacNavigation.swift'], '@MainActor final class MacUnsaved: ObservableObject {', '\n}\n')
static_check('keep keepTitle: String = "Keep editing"' in _r2unsaved
             and _r2unsaved.index('let keep = alert.addButton(withTitle: keepTitle)') < _r2unsaved.index('MacAlertKeys.give(alert, safe: keep, other: discard, save: save)')
             < _r2unsaved.index('alert.beginSheetModal(for: window)'),
             '4.45.0 round 2 IOS2-11: the question shown on a sheet is given its keys before it opens')

# IOS2-12: a bordered button is one view whether it is on or off.
_r2bordered = swift_decl(_r2['AccessibilityHelpers.swift'], 'private struct BrandBorderedLook<Label: View>: View')
_r2bordered = _r2bordered[_r2bordered.index('        label\n'):]
static_check('.foregroundStyle(enabled ? colours.label : colours.dimmedLabel)' in _r2bordered
             and '.background(shape.fill(enabled ? (pressed ? colours.pressed : colours.fill) : colours.dimmedFill))' in _r2bordered
             and 'if enabled' not in _r2bordered and 'else' not in _r2bordered,
             '4.45.0 round 2 IOS2-12: the iPhone\'s bordered button stays the same view when it turns on or off (only its colours change), so VoiceOver keeps its place on a button that dims itself when pressed')

# ---------------------------------------------------------------------------------------------
# 4.45.0 round 2, accessibility (WCAG 2.2): the iPhone findings WI2-1 to WI2-10 and the Mac
# findings WM2-0 to WM2-5 with the older ones. Text pins, and the pure rules compiled and run
# (Foundation only: nothing here makes a window, an app object or an accessibility query).
_w2 = {p.name: p.read_text() for p in sorted((root / 'ios/Sources').glob('*.swift'))}
_w2mac = {p.name: p.read_text() for p in sorted((root / 'ios/Mac').glob('*.swift'))}
_w2help, _w2quiz, _w2admin = _w2['AccessibilityHelpers.swift'], _w2['ClientQuizzes.swift'], _w2['AdminViews.swift']
_w2update, _w2lock, _w2keys = _w2['AdminUpdateView.swift'], _w2mac['MacAppLock.swift'], _w2mac['MacRowKeys.swift']
_w2probe = (root / 'tests/mac_rowkeys_probe/Probe.swift').read_text()
_w2runsh = (root / 'tests/mac_rowkeys_probe/run.sh').read_text()
_w2guide = (root / 'MAC-APP.md').read_text()
_w2self = Path(__file__).read_text()


def _w2calls(text, name):
    """Every `.name(…)` call in `text`, whole (parentheses matched, strings skipped)."""
    out = []
    for m in re.finditer(r'\.' + name + r'\(', text):
        i, depth, quoted = m.end(), 1, False
        while depth:
            c = text[i]
            if c == '"' and text[i - 1] != '\\':
                quoted = not quoted
            elif not quoted:
                depth += (c == '(') - (c == ')')
            i += 1
        out.append(text[m.start():i])
    return out


# WI2-1: a notice that takes VoiceOver takes it once, not each time its row is drawn again.
static_check('QuizNotice(text: status, takesFocus: statusTakesFocus) { statusTakesFocus = false }' in _w2quiz
             and '.onAppear { if OfflineNoticeSaid.shouldSay(text, last: OfflineNoticeSaid.last) { say() } }' in _w2['OfflineCache.swift']
             and '.onValueChange(of: savedAt) { _ in say() }' in _w2['OfflineCache.swift'],
             '4.45.0 round 2 WI2-1: "Quiz closed." takes VoiceOver once, and the offline notice is not said again each time its row is scrolled back into view')

# WI2-2, WI2-9: a bordered button is drawn by the app, so its colours are the ones worked out.
_w2look = swift_decl(_w2help, 'private struct BrandBorderedLook<Label: View>: View')
static_check('@Environment(\\.colorSchemeContrast) private var contrast' in _w2look and '@Environment(\\.isEnabled) private var enabled' in _w2look
             and 'BrandBorderedColours.colours(dark: scheme == .dark, increased: contrast == .increased)' in _w2look
             and '.overlay { shape.strokeBorder(enabled ? (colours.border ?? .clear) : .clear, lineWidth: 1) }' in _w2look
             and 'Button(configuration).buttonStyle(BrandBorderedStyle())' in swift_decl(_w2help, 'struct AppBorderedButtonStyle: PrimitiveButtonStyle')
             and 'BrandBorderedLook(pressed: configuration.isPressed, label: configuration.label)' in _w2help
             and 'BorderedColours.drawn(brand: BorderedColours.RGB(Double(r), Double(g), Double(b)), dark: dark, increased: increased)' in _w2help
             and 'UITraitCollection(accessibilityContrast: increased ? .high : .normal)' in _w2help
             and 'Label("Sharing", systemImage: "person.2").borderedMenuLabel()' in _w2['DocumentsAndHomework.swift']
             and 'borderedMenuColours' not in ''.join(_w2.values()) and 'private struct BrandBordered: ViewModifier' not in _w2help,
             '4.45.0 round 2 WI2-2, WI2-9: the iPhone\'s bordered button (and the one bordered menu) is drawn by the app from the colours worked out for the appearance and for Increase Contrast, on an opaque fill; nothing is left to the system\'s bordered style')

# WI2-3: Voice Control. A control whose spoken name carries help keeps a short name to say.
_w2helper = swift_decl(_w2help, 'private struct HelpInLabel: ViewModifier')
_w2nolabel = [c[:60] for t in list(_w2.values()) + list(_w2mac.values()) for c in _w2calls(t, 'helpInLabel') if 'label:' not in c]
static_check('var short: [Text] = []' in _w2helper and '.accessibilityInputLabels(short)' in _w2helper
             and 'let short = (inputLabels ?? label.map { [$0] } ?? []).filter {' in _w2help and 'short: short.map { Text($0) }))' in _w2help
             and 'modifier(HelpInLabel(help: help, whole: label.map { $0 + Text(", ") + help }, short: label.map { [$0] } ?? []))' in _w2help
             and 'Text(title).accessibilityLabel(said).accessibilityInputLabels([title])' in swift_decl(_w2help, 'struct PickerTitle: View')
             and _w2nolabel == [],
             '4.45.0 round 2 WI2-3, WI2-10 (and the Mac\'s W7, MC10): every helpInLabel call names its control, so the help is in the name on every iOS and macOS the app runs on (no hint left), and the name to say to Voice Control is the short one (%s)' % _w2nolabel[:3])

# WI2-4: help that is said is shown.
_w2choice = swift_func(_w2admin, 'private var oneChoice: some View {')
_w2custom = swift_decl(_w2['ClientEditSheet.swift'], 'struct CustomFieldEditor: View')
_w2folded = swift_decl(_w2help, 'struct FoldedRows<Label: View, Content: View>: View')
static_check('.accessibilityHidden(true)' in _w2choice and 'setsID: false' in _w2choice and '.id(FormFieldID(name: errorName.lowercased()))' in _w2choice
             and '.accessibilityHidden(true)' in _w2custom and 'setsID: false' in _w2custom and '.id(FormFieldID(name: field.label.lowercased()))' in _w2custom
             and 'Text(help).font(.caption).foregroundStyle(Color.secondaryText)' in _w2folded and '.helpInLabel(help)' not in _w2folded
             and 'Cannot be changed after the record is created.").font(.caption)' in _w2['ATServicesView.swift']
             and 'var hint: String? = nil' in swift_decl(_w2['ProcurementView.swift'], 'struct KeyboardCaptionedField: View')
             and '"Matching templates (\\(' in _w2['TrackDetailView.swift'] and '.helpInLabel("Fills in the goal form with this template.")' not in _w2['TrackDetailView.swift'],
             '4.45.0 round 2 WI2-4: a menu field\'s help in Administration and in a client\'s custom fields is drawn under the field as well as said with it (once), and so is the help of a folded group, a fixed field and a number box; a goal template no longer repeats its help on every row')

# WI2-5: the place across the lock on Software update and the Administration list.
_w2home = swift_decl(_w2admin, 'struct AdminHomeView: View')
static_check('func adminPlaced(_ id: String) -> some View' in _w2admin and 'struct AdminPlacing' in _w2admin
             and 'place.lock(order: rowOrder)' in _w2home and '.onValueChange(of: restored) { _ in putBack(proxy) }' in _w2home
             and '.adminPlaced("section-\\(group.title)-\\(section.id)")' in _w2home
             and 'if locked { place.lock(order: Self.rowOrder) }' in _w2update and '.onValueChange(of: model.restored) { _ in putBack(proxy) }' in _w2update
             and 'if !kept, update != nil, error == nil { restored += 1 }' in _w2update
             and 'func placed(_ row: AdminUpdateRows) -> some View { id(row.id).adminPlaced(row.id) }' in _w2update
             and '.adminPlaced("\\(scope)-\\(index)")' in _w2['KnowledgeView.swift'],
             '4.45.0 round 2 WI2-5: Software update and the Administration list note where the person was (scroll, VoiceOver, keyboard) when the app locks and put it back after the unlock, as the section screens do')

# WI2-6, WI2-7, WI2-8.
static_check('Task { await load(api, afterFilter: true) }' in _w2admin and 'switch AdminLayout.filterLanding(groups) {' in _w2admin
             and 'A11y.announce(words, queued: true)' in _w2admin,
             '4.45.0 round 2 WI2-6: a filter that builds the screen again tells its result once: VoiceOver goes to the heading that holds the count, or one sentence is said')
_w2section = swift_decl(_w2quiz, 'struct PracticeQuizzesSection: View')
static_check('@AccessibilityFocusState private var focusedSpot: QuizRules.ListLanding?' in _w2section
             and _w2section.count('focusedSpot = QuizRules.landing(afterRemovingAt: place, remaining: quizzes.map(\\.id), canWrite: !tracks.isEmpty)') == 2
             and '.accessibilityFocused($focusedSpot, equals: .write)' in _w2section and '.accessibilityFocused($focusedSpot, equals: .empty)' in _w2section
             and '.accessibilityFocused($focusedSpot, equals: .quiz(quiz.id))' in _w2section,
             '4.45.0 round 2 WI2-7: after a draft quiz is deleted (from the list or from its sheet) VoiceOver is put on the quiz that took its place, else on "Write a practice quiz" or the line that says there are none')
static_check('private func quizNamed(_ words: String, _ title: String, language: String) -> Text {\n    Text(AttributedString(words + ": ") + quizText(title, language: language))' in _w2quiz
             and _w2quiz.count('.accessibilityLabel(quizNamed(') == 5 and not re.search(r'\.accessibilityLabel\("[^"\n]*\\\(quiz\.title\)"\)', _w2quiz),
             '4.45.0 round 2 WI2-8: a quiz button\'s name ends with the quiz\'s title marked with the quiz\'s language, as one name and one stop')

# WM2-0: the probe and the alert program run only on GitHub's test Mac; the app's own part.
_w2probecode = re.sub(r'(?m)^\s*//[^\n]*\n', '', _w2probe)   # the code, without its comment lines
_w2run = _w2probecode[_w2probecode.index('@MainActor func run() -> Int32 {'):]
static_check(_w2run.index('guard ProbeGuard.allowed(environment: ProcessInfo.processInfo.environment) else {') < _w2run.index('NSWorkspace.shared.isVoiceOverEnabled')
             < _w2run.index('NSApplication.shared') and _w2probecode.count('NSApplication.shared') == 1 and 'PROBE_UNSERVED' in _w2run
             and _w2run.index('print(ProbeGuard.skippedVoiceOver)\n        return 0') < _w2run.index('let app = NSApplication.shared')
             and 'for try in' not in _w2runsh and 'running it again' not in _w2runsh
             and _w2runsh.index('if [ "${GITHUB_ACTIONS:-}" != "true" ] || pgrep -x VoiceOver >/dev/null 2>&1; then') < _w2runsh.index('if ! swiftc') < _w2runsh.index('run_one "$@"')
             and '${CI' not in _w2runsh and ('environ.get(' + "'CI')") not in _w2self and ('environ[' + "'CI']") not in _w2self
             and _w2self.count("if os.environ.get('GITHUB_ACTIONS') != 'true' or _r2voiceover:\n    print('SKIPPED: ") == 1
             and _w2self.index("if os.environ.get('GITHUB_ACTIONS') != 'true' or _r2voiceover:\n    print('SKIPPED: ") < _w2self.index("_r2ran = subprocess.run([str(Path(_r2tmp) / 't')], capture_output=True, text=True, timeout=60)"),
             '4.45.0 round 2 WM2-0: the row-keys probe returns before it touches AppKit unless it is on GitHub\'s test Mac, and before the app object if VoiceOver runs, in both modes and with no second try; run.sh and the alert test keep the same guard and build nothing elsewhere')
_w2hide = swift_func(_w2lock, 'private func hide(_ window: NSWindow) {')
_w2show = swift_func(_w2lock, 'private func showHiddenWindows() -> (front: NSWindow?, focus: [SavedFocus], hadLockWindow: Bool) {')
static_check('window.setAccessibilityElement(false)' in _w2hide and 'element: window.isAccessibilityElement()' in _w2hide
             and 'if window.firstResponder !== window { _ = window.makeFirstResponder(nil) }' in _w2hide
             and _w2hide.index('focus: savedFocus(of: window)') < _w2hide.index('window.contentView?.isHidden = true') < _w2hide.index('window.setAccessibilityElement(false)')
             and 'window.setAccessibilityElement(item.element)' in _w2show and 'takeBacks = LockKeyTakeBacks()' in _w2show
             and 'else { return }\n                    self.takeKeyBack()' in _w2lock
             and 'if takeBacks.allow(at: ProcessInfo.processInfo.systemUptime) {\n            lockWindow.makeKey()' in swift_func(_w2lock, 'private func takeKeyBack() {')
             and '} else if shown.hadLockWindow, let main = MacMainWindow.shared.window, main.isVisible, !main.isKeyWindow {\n                main.makeKey()' in _w2lock,
             '4.45.0 round 2 WM2-0 (the lock with a sheet open): a hidden sheet is no accessibility element and holds no keyboard focus, the lock screen\'s window takes the keyboard back a few times at once and then only after a pause, and after the unlock a window that can be seen has the keyboard')
static_check('if MacRowKeys.publishes(voiceOver: voiceOver) { enabled = true }' in _w2keys and '.transformEnvironment(\\.accessibilityEnabled) { enabled in' in _w2keys
             and '.onReceive(NSWorkspace.shared.publisher(for: \\.isVoiceOverEnabled).receive(on: RunLoop.main)) { voiceOver = $0 }' in _w2keys,
             '4.45.0 round 2 WM2-0: the app says "build the rows\' elements" only while VoiceOver is off; with VoiceOver on the value is the system\'s own, and the views are the same either way')

# WM2-1 to WM2-5 and the older Mac findings.
_w2unsaved = between(_w2['MacNavigation.swift'], '@MainActor final class MacUnsaved: ObservableObject {', '\n}\n')
static_check('showAlert(title: "Leave without saving \\(what)?", lead: Self.keepLead, discard: "Discard changes", on: window,\n                      later: window === MacMainWindow.shared.window) { if $0 == .discard { action() } }' in _w2unsaved
             and 'window !== MacMainWindow.shared.window {\n            // A sheet' not in _w2unsaved
             and 'alert.informativeText = Self.detail(lead, save: saveTitle != nil)' in _w2unsaved
             and 'nonisolated static let keysNote = "Return or Escape keeps editing. Command-D discards."' in _w2unsaved
             and '.discardQuestion("What you typed in \\(title) is not saved yet.", asking: $askingLeave, discard: "Discard what I typed") {' in _w2admin
             and _w2admin.count('askingLeave = true') == 3 and 'askLeave()' not in _w2admin
             and 'Button("Discard changes", role: .destructive) { unsaved.discard() }\n                .keyboardShortcut("d", modifiers: .command)' in _w2mac['MacApp.swift']
             and 'Return or Escape keeps editing, Command-D discards. The question says so in its own words.' in _w2guide,
             '4.45.0 round 2 WM2-2: "Leave without saving …?" and Administration\'s own question are one alert with the same keys in the window and in a sheet (Return and Escape keep editing, Command-D discards), and the keys are in the question\'s own sentence, which adds no stop')
_w2begin = swift_func(_w2keys, 'private static func begin(_ list: NSTableView, row newRow: Int, index newIndex: Int) {')
static_check(_w2begin.count('list.scrollRowToVisible(newRow)') == 2 and _w2begin.rindex('list.scrollRowToVisible(newRow)') < _w2begin.rindex('show()')
             and 'Tab scrolls the row into view first' in _w2guide
             and 'A known limit: the ring is drawn by the app and is not the Mac\'s own keyboard focus' in _w2guide and '.post(' not in _w2keys,
             '4.45.0 round 2 WM2-3, WM2-4: Tab brings the row into view before the ring is drawn; that Zoom\'s follow-keyboard-focus does not follow the ring is said in the guide as a known limit (no untried accessibility notification is posted)')
static_check("It is checked by an automated test on GitHub's Mac with VoiceOver off" in _w2guide and 'It was checked' not in _w2guide
             and '| Go | Refresh | Command-R | Signed in and unlocked |' in _w2guide
             and '| Edit | Search | Command-F | No sheet open; staff who may open Clients.' in _w2guide
             and 'named "Voice Assistant: " and then the button\'s name at that moment (Voice Assistant: Start listening, …)' in _w2guide
             and 'micTitle: "Voice Assistant: \\(micLabel)"' in _w2['VoiceAssistant.swift']
             and '.keyboardShortcut("f", modifiers: .command)\n                .disabled(!canSwitch || !api.can("clients"))' in _w2mac['MacApp.swift']
             and re.search(r'\.keyboardShortcut\("r", modifiers: \.command\)\s*\n\s*\.disabled\(!ready\)', _w2mac['MacApp.swift']),
             '4.45.0 round 2 WM2-1, WM2-5: the guide claims nothing that has not happened about the Tab test, and its rows for Refresh, Search and the assistant\'s microphone command are what the code does')
static_check('let _: Section<MacSectionTitle, EmptyView, EmptyView> = section' in _w2mac['MacTextSize.swift']
             and 'Platform.pointerWords(" To log these hours anyway' in _w2['LogHoursView.swift']
             and 'Platform.pointerWords(" To log this expense anyway' in _w2['TrackDetailView.swift'],
             '4.45.0 round 2 (older, MC16): a plain Section title on the Mac is a heading for VoiceOver, once, and the compiler checks that the stand-in is the one used; the two "tap" sentences left say "click" on the Mac')

# The pure rules, run as written.
_w2quizmodel = _w2quiz[_w2quiz.index('// MARK: - Models and rules (Foundation only)'):_w2quiz.index('// MARK: - Screens')]
_w2rules = 'import Foundation\n' + '\n'.join([
    swift_decl(_w2help, 'enum BorderedColours'), swift_decl(_w2help, 'enum BorderedMetrics'), swift_decl(_w2update, 'enum AdminUpdateRows: String, CaseIterable'),
    swift_decl(_w2['OfflineCache.swift'], 'enum OfflineNoticeSaid'), swift_decl(_w2lock, 'struct LockKeyTakeBacks'), swift_decl(_w2probe, 'enum ProbeGuard')])
_w2main = r'''import Foundation
func check(_ ok: Bool, _ label: String) { if !ok { print("FAIL: " + label); exit(1) }; print("PASS: " + label) }
typealias RGB = BorderedColours.RGB
func hex(_ s: String) -> RGB {
    let v = Int(s, radix: 16)!
    return RGB(Double((v >> 16) & 255) / 255, Double((v >> 8) & 255) / 255, Double(v & 255) / 255)
}
func ratio(_ a: RGB, _ b: RGB) -> Double { BorderedColours.contrast(a, b) }

// WI2-2, WI2-9: what the button is drawn with, for any brand, appearance and contrast setting.
let brands = ["1E3A8A", "C2D0FB", "B91C1C", "FFD60A", "6B7280", "047857", "000000", "FFFFFF", "FF6A00", "7C3AED", "0EA5E9", "F9A8D4"]
var lowest = 21.0, lowestDimmed = 21.0, lowestPressed = 21.0, pressedHolds = true, dimmedIsWeaker = true, borders = true, greys = true
for brand in brands {
    for dark in [false, true] {
        for increased in [false, true] {
            let d = BorderedColours.drawn(brand: hex(brand), dark: dark, increased: increased)
            lowest = min(lowest, ratio(d.label, d.fill))
            lowestPressed = min(lowestPressed, ratio(d.label, d.pressed))
            lowestDimmed = min(lowestDimmed, ratio(d.dimmedLabel, d.dimmedFill))
            if ratio(d.label, d.pressed) < ratio(d.label, d.fill) { pressedHolds = false }
            if ratio(d.dimmedLabel, d.dimmedFill) >= ratio(d.label, d.fill) { dimmedIsWeaker = false }
            if (d.border != nil) != increased || (d.border != nil && d.border != d.label) { borders = false }
            for grey in [d.dimmedLabel, d.dimmedFill] where abs(grey.r - grey.g) > 0.0001 || abs(grey.g - grey.b) > 0.0001 { greys = false }
        }
    }
}
check(lowest >= 7 && lowestPressed >= 7,
      "for twelve brand colours, light and dark, with and without Increase Contrast, the words are 7:1 or more on the fill the button is drawn with, pressed too (lowest \(lowest), pressed \(lowestPressed))")
check(pressedHolds, "a pressed button's fill never has less contrast with the words than the fill at rest")
check(lowestDimmed >= BorderedColours.dimmedAtLeast && BorderedColours.dimmedAtLeast == 4.5 && dimmedIsWeaker && greys,
      "a button that is off is grey on grey at 4.5:1 or more, and always weaker than the same button when it is on (lowest \(lowestDimmed))")
check(borders, "with Increase Contrast the button has an edge in the colour of its words; without, none")
let lightDrawn = BorderedColours.drawn(brand: hex("1E3A8A"), dark: false, increased: false)
let darkDrawn = BorderedColours.drawn(brand: hex("C2D0FB"), dark: true, increased: false)
check(ratio(lightDrawn.label, lightDrawn.fill) > 7.5 && ratio(lightDrawn.label, lightDrawn.fill) < 7.6
      && ratio(darkDrawn.label, darkDrawn.fill) > 7.25 && ratio(darkDrawn.label, darkDrawn.fill) < 7.35,
      "the default brand: 7.52:1 in the light appearance and 7.29:1 in the dark one, on the worst fill, which is the one drawn")
check(BorderedColours.backdrops(dark: true, increased: false) == BorderedColours.backdrops(dark: true)
      && BorderedColours.backdrops(dark: false, increased: true) != BorderedColours.backdrops(dark: false),
      "the backdrops with Increase Contrast are the system's own for that setting; without it they are the ones round 1 used")
let sizes: [BorderedMetrics.Control] = [.mini, .small, .regular, .large, .extraLarge]
check(sizes.allSatisfy { BorderedMetrics.of($0).minHeight >= 28 && BorderedMetrics.of($0).horizontal >= 8 }
      && BorderedMetrics.of(.large).minHeight >= 44 && BorderedMetrics.of(.extraLarge).minHeight >= BorderedMetrics.of(.large).minHeight
      && BorderedMetrics.of(.regular).minHeight > BorderedMetrics.of(.small).minHeight,
      "the drawn button keeps a size for each control size, and the large target is 44 points or more high")

// WI2-5: the rows of Software update.
let order = AdminUpdateRows.order
check(Set(order).count == order.count && order.first == "update-installed" && order.last == "update-again"
      && order.firstIndex(of: "update-backup")! < order.firstIndex(of: "update-tick")! && order.firstIndex(of: "update-tick")! < order.firstIndex(of: "update-install")!
      && order.firstIndex(of: "update-download")! < order.firstIndex(of: "update-offered-notes-0")!
      && order.firstIndex(of: "update-offered-notes-399")! < order.firstIndex(of: "update-packageSummary")!
      && order.firstIndex(of: "update-packageProblems")! < order.firstIndex(of: "update-package-notes-0")!
      && AdminUpdateRows.allCases.allSatisfy { $0.id == "update-" + $0.rawValue },
      "every row of Software update has its own id, in the order the screen draws them, the release notes' paragraphs in their place")

// WI2-1: the offline notice.
check(OfflineNoticeSaid.shouldSay("Showing data saved at 9:40", last: nil) && !OfflineNoticeSaid.shouldSay("Showing data saved at 9:40", last: "Showing data saved at 9:40")
      && OfflineNoticeSaid.shouldSay("Showing data saved at 9:55", last: "Showing data saved at 9:40"),
      "a notice drawn again does not say the sentence it said last; a new sentence is said")

// WM2-0: the lock screen's window and a hidden sheet.
var takes = LockKeyTakeBacks()
let first = (0..<5).map { takes.allow(at: 100 + Double($0) * 0.01) }
check(first == [true, true, true, false, false] && LockKeyTakeBacks.most == 3 && LockKeyTakeBacks.pause >= 0.5,
      "the lock screen's window takes the keyboard back three times at once; a fourth and fifth within the two seconds wait")
check(!takes.allow(at: 101.9) && takes.allow(at: 102.05) && takes.allow(at: 102.06) && takes.allow(at: 102.07) && !takes.allow(at: 102.08),
      "after two seconds it may again, three times; never more than three in any two seconds")
var backwards = LockKeyTakeBacks()
_ = backwards.allow(at: 50); _ = backwards.allow(at: 50.1); _ = backwards.allow(at: 50.2)
check(backwards.allow(at: 10), "a clock that went back does not hold the keyboard away from the lock screen")

// WM2-0: the probe.
check(ProbeGuard.allowed(environment: ["GITHUB_ACTIONS": "true"]) && !ProbeGuard.allowed(environment: [:]) && !ProbeGuard.allowed(environment: ["CI": "true"])
      && !ProbeGuard.allowed(environment: ["GITHUB_ACTIONS": "1"]) && !ProbeGuard.allowed(environment: ["GITHUB_ACTIONS": "TRUE", "CI": "1", "PROBE_UNSERVED": "1"])
      && !ProbeGuard.allowed(environment: ["GITHUB_ACTIONS": ""]),
      "the probe may run only where GITHUB_ACTIONS is exactly \"true\": CI, PROBE_UNSERVED or any other setting does not open it")

// WI2-7: where VoiceOver goes when a quiz has left the list.
check(QuizRules.landing(afterRemovingAt: 1, remaining: [10, 30], canWrite: true) == .quiz(30)
      && QuizRules.landing(afterRemovingAt: 2, remaining: [10, 20], canWrite: true) == .quiz(20)
      && QuizRules.landing(afterRemovingAt: 0, remaining: [20, 30], canWrite: false) == .quiz(20)
      && QuizRules.landing(afterRemovingAt: nil, remaining: [20, 30], canWrite: true) == .quiz(20)
      && QuizRules.landing(afterRemovingAt: 0, remaining: [], canWrite: true) == .write
      && QuizRules.landing(afterRemovingAt: 0, remaining: [], canWrite: false) == .empty
      && QuizRules.landing(afterRemovingAt: 99, remaining: [7], canWrite: true) == .quiz(7),
      "after a quiz leaves the list: the one that took its place, the one before it after the last, \"Write a practice quiz\" when none is left, else the line that says so")

// WI2-6: what a filter's result is told with.
func row(_ id: String) -> AdminLine { AdminLine(id: id, kind: .row(AdminRow(id: id, title: id, values: [], links: [], forms: []))) }
func group(_ id: String, _ heading: String?, _ lines: [AdminLine]) -> AdminGroup { AdminGroup(id: id, heading: heading, level: 3, anchor: nil, lines: lines) }
let filters = group("g0", "Filter", [AdminLine(id: "t", kind: .text("Choose what to show."))])
check(AdminLayout.filterLanding([filters, group("g1", "Audit log (2)", [row("a"), row("b")])]) == .heading(group: "g1")
      && AdminLayout.filterLanding([filters, group("g1", "Audit log (0)", [AdminLine(id: "n", kind: .empty)])]) == .heading(group: "g1")
      && AdminLayout.filterLanding([filters, group("g1", nil, [row("a"), row("b")]), group("g2", "More (1)", [row("c")])]) == .say("3 rows are listed with this filter.")
      && AdminLayout.filterLanding([filters, group("g1", nil, [row("a")])]) == .say("1 row is listed with this filter.")
      && AdminLayout.filterLanding([filters, group("g1", "  ", [AdminLine(id: "n", kind: .empty)])]) == .say("Nothing is listed with this filter.")
      && AdminLayout.filterLanding([filters]) == .say("The section was read again with the filter."),
      "a filter's result: the heading of the first list (its words hold the count), else one sentence with the number of rows, or that nothing is listed")
'''
with tempfile.TemporaryDirectory(prefix='cms-r2wcag-') as _w2tmp:
    (Path(_w2tmp) / 'main.swift').write_text(_w2main)
    (Path(_w2tmp) / 'Rules.swift').write_text(_w2rules)
    (Path(_w2tmp) / 'QuizModel.swift').write_text('import Foundation\n' + _w2quizmodel)
    (Path(_w2tmp) / 'AdminModel.swift').write_text(_w2['AdminModel.swift'])
    subprocess.run(['swiftc', '-module-cache-path', str(Path(_w2tmp) / 'm')] + [str(Path(_w2tmp) / n) for n in ('main.swift', 'Rules.swift', 'QuizModel.swift', 'AdminModel.swift')]
                   + ['-o', str(Path(_w2tmp) / 't')], check=True)
    _w2ran = subprocess.run([str(Path(_w2tmp) / 't')], capture_output=True, text=True)
    print(_w2ran.stdout, end='')
    static_check(_w2ran.returncode == 0 and _w2ran.stdout.count('PASS: ') == 15,
                 '4.45.0 round 2 accessibility: the bordered button\'s colours and sizes, the rows of Software update, the offline notice, the lock\'s take-back limit, the probe\'s guard, the quiz list\'s landing and a filter\'s result run as the app runs them (Foundation only; nothing is shown)')

# WM2-2, the forms: every "discard what you typed?" question of the app is the one shared question
# (discardQuestion → MacUnsaved.askOwn on the Mac), so none is left on the Mac with a Discard that
# has no key. A line that builds a Discard button with the destructive role is allowed only in an
# iPhone-only branch, or with Command-D on it, or as one of the two "delete a stored offline entry"
# lines (a delete confirmation, not a form's question).
def _w2maclines(text):
    """(line number, line) for every line the Mac build compiles."""
    out, stack = [], []
    for n, line in enumerate(text.split('\n'), 1):
        s = line.strip()
        if s.startswith('#if'):
            stack.append('ios' if ('os(iOS)' in s or '!os(macOS)' in s) else 'mac' if 'os(macOS)' in s else 'other')
        elif s.startswith('#else') and stack:
            stack[-1] = {'mac': 'ios', 'ios': 'mac'}.get(stack[-1], 'other')
        elif s.startswith('#endif') and stack:
            stack.pop()
        elif 'ios' not in stack:
            out.append((n, line))
    return out


_w2keyless = []
for _w2name, _w2text in list(_w2.items()) + list(_w2mac.items()):
    _w2lines = _w2maclines(_w2text)
    for _w2i, (_w2n, _w2line) in enumerate(_w2lines):
        if _w2line.strip().startswith('//'):
            continue
        _w2is_discard = re.search(r'Button\((?:"[^"\n]*[Dd]iscard[^"\n]*"|discard)[,)][^\n]*role: \.destructive|Button\((?:"[^"\n]*[Dd]iscard[^"\n]*"|discard), role: \.destructive', _w2line)
        _w2is_keep = re.search(r'Button\("Keep (?:editing|rating)", role: \.cancel\)', _w2line)
        if not (_w2is_discard or _w2is_keep):
            continue
        _w2near = _w2line + (_w2lines[_w2i + 1][1] if _w2i + 1 < len(_w2lines) else '')
        if _w2is_discard and '.keyboardShortcut("d", modifiers: .command)' in _w2near:
            continue
        if _w2is_keep and any('.keyboardShortcut("d", modifiers: .command)' in l for _, l in _w2lines[max(0, _w2i - 3):_w2i]):
            continue
        if _w2name == 'DashboardView.swift' and ('{ discarding = entry }' in _w2line or '{ discard(entry) }' in _w2line):
            continue
        _w2keyless.append('%s:%d' % (_w2name, _w2n))
_w2question = swift_decl(_w2['ClientEditSheet.swift'], 'private struct DiscardQuestion: ViewModifier')
static_check(_w2keyless == []
             and 'MacUnsaved.shared.askOwn(title, lead: message ?? "", keep: keep, save: save, discard: discard) { answer in' in _w2question
             and _w2question.index('case .discard: onDiscard()') < _w2question.index('asking = false')
             and 'content.confirmationDialog(title, isPresented: $asking, titleVisibility: .visible) { buttons }' in _w2question
             and '.discardQuestion(question, asking: asking, discard: "Discard", onDiscard: discard)' in swift_func(_w2['ClientEditSheet.swift'], 'func discardChangesGuard(hasChanges: Bool, busy: Bool, question: String,')
             and sum(t.count('.discardChangesGuard(') for t in _w2.values()) >= 40
             and all('.discardQuestion(' in _w2[n] for n in ('AccommodationsView.swift', 'AdminViews.swift', 'CompetencyView.swift', 'FollowupsView.swift', 'IncidentsView.swift',
                                                            'KnowledgeView.swift', 'LettersView.swift', 'ScoredAssessmentsView.swift'))
             and _w2['IncidentsView.swift'].count('.discardQuestion(') == 2
             and 'save?.keyEquivalent = "s"\n        save?.keyEquivalentModifierMask = [.command]' in _w2mac['MacAlertKeys.swift']
             and 'nonisolated static let keysNoteWithSave = "Return or Escape keeps editing. Command-S saves. Command-D discards."' in _w2unsaved
             and 'guard !asking, !alertUp else { answer(.keep); return true }' in _w2unsaved
             and "The same holds for every form's own question when you cancel it with something typed" in _w2guide and 'Command-S saves.' in _w2guide,
             '4.45.0 round 2 WM2-2 (the forms): every form\'s and screen\'s own "discard what you typed?" question is the one shared question; on the Mac it is the app\'s alert with Return and Escape to keep editing, Command-D to discard and Command-S where saving is offered, and no Discard button the Mac shows is left without a key (%s)' % _w2keyless[:4])


# ---- 4.46.0: one recording updates everything (ios/Sources/SessionUpdates.swift) ----
_su = (root / 'ios/Sources/SessionUpdates.swift').read_text()
_su_view = (root / 'ios/Sources/ClientsView.swift').read_text()
_su_api = (root / 'ios/Sources/API.swift').read_text()
_su_rules = _su[_su.index('// MARK: - Models and rules (Foundation only)'):_su.index('// MARK: - Note form rows')]
_su_run = 'import Foundation\n' + r'''
func check(_ ok: Bool, _ label: String) { if !ok { print("FAIL: " + label); exit(1) }; print("PASS: " + label) }
let decoder = JSONDecoder(); decoder.keyDecodingStrategy = .convertFromSnakeCase
struct Reply: Decodable { let goalUpdates: [GenGoalUpdate]?; let tasks: [GenTask]?; let hours: GenHours?; let hoursNote: String? }
let json = """
{"goal_updates":[{"goal_id":7,"goal":"Read a web page by headings","track_id":3,"track":"Screen reader training","current_status":"In Progress","current_pct":40,"status":"In Progress","progress_pct":60,"note":"Found every heading."},
                 {"goal_id":9,"goal":"Send an email","track_id":3,"track":"Screen reader training","current_status":"Not Started","current_pct":0,"status":"In Progress","progress_pct":10,"note":""}],
 "tasks":[{"title":"Send the keystroke sheet","due":"2026-12-18"},{"title":"Call the counselor","due":""}],
 "hours":{"hours":1.25,"date":"2026-12-10","description":"Practised headings."},"hours_note":null}
"""
let reply = try! decoder.decode(Reply.self, from: Data(json.utf8))
let older = try! decoder.decode(Reply.self, from: Data("{}".utf8))
var goals = reply.goalUpdates!.map { g -> GenGoalUpdate in var g = g; g.pctText = String(g.progressPct); return g }
var tasks = reply.tasks!
check(goals.count == 2 && goals[0].goalId == 7 && goals[0].include && goals[0].currentPct == 40 && goals[0].pctText == "60" && tasks.count == 2 && tasks[0].include
      && reply.hours?.hours == 1.25 && reply.hours?.date == "2026-12-10" && older.goalUpdates == nil && older.tasks == nil && older.hours == nil,
      "the drafts decode from the server's reply, each switched on; an older server's reply without them still decodes")
check(SessionUpdateRules.percent(" 60 ") == 60 && SessionUpdateRules.percent("0") == 0 && SessionUpdateRules.percent("100") == 100
      && ["", "101", "-1", "5.5", "50%", "1000", "ten"].allSatisfy { SessionUpdateRules.percent($0) == nil }
      && SessionUpdateRules.hours("1,5") == nil && SessionUpdateRules.hours("1.5") == 1.5 && SessionUpdateRules.hours(".25") == 0.25 && SessionUpdateRules.hours("24") == 24
      && ["", "0", "24.01", "-1", "1h", "1.2.3", "."].allSatisfy { SessionUpdateRules.hours($0) == nil }
      && SessionUpdateRules.hoursText(1.25) == "1.25" && SessionUpdateRules.hoursText(1) == "1" && SessionUpdateRules.hoursText(0.5) == "0.5" && SessionUpdateRules.hoursText(10) == "10",
      "a typed percent is a whole number from 0 to 100, typed hours are more than 0 and at most 24, and hours are shown without trailing zeros")
goals[0].include = false
goals[1].pctText = "150"
tasks[0].include = false
var hours = SessionHoursDraft(hoursText: "lots", description: " ", date: "2026-12-10")
let first = SessionUpdateRules.problem(goals: goals, hours: hours)
hours.hoursText = "1.25"
let second = SessionUpdateRules.problem(goals: [], hours: hours)
hours.description = "Practised headings."
var off = hours; off.include = false; off.hoursText = ""
check(first?.field == "Goal 2 percent complete" && first?.message.hasPrefix("Goal 2 percent complete: ") == true
      && SessionUpdateRules.problem(goals: [], hours: SessionHoursDraft(hoursText: "lots", description: "x", date: ""))?.field == "Hours worked"
      && second?.field == "Hours description" && SessionUpdateRules.problem(goals: [], hours: hours) == nil
      && SessionUpdateRules.problem(goals: [goals[0]], hours: off) == nil && SessionUpdateRules.problem(goals: [], hours: nil) == nil,
      "Save is stopped by a switched-on goal's unreadable percent and by switched-on hours without a number or a description, each named by its own field; switched-off rows are not checked")
goals[1].pctText = "15"; goals[1].note = "  Wrote the address.  "
let sentGoals = SessionUpdateRules.goalPayload(goals), sentTasks = SessionUpdateRules.taskPayload(tasks), sentHours = SessionUpdateRules.hoursPayload(hours)
check(SessionUpdateRules.sentGoalRows(goals) == [2] && SessionUpdateRules.sentTaskRows(tasks) == [2] && sentGoals.count == 1
      && sentGoals[0]["goal_id"] as? Int == 9 && sentGoals[0]["status"] as? String == "In Progress" && sentGoals[0]["progress_pct"] as? Int == 15 && sentGoals[0]["note"] as? String == "Wrote the address."
      && sentGoals[0].count == 6 && sentGoals[0]["expected_status"] as? String == "Not Started" && sentGoals[0]["expected_pct"] as? Int == 0 && sentTasks.count == 1 && sentTasks[0]["title"] as? String == "Call the counselor" && sentTasks[0]["due"] as? String == ""
      && sentHours?["hours"] as? Double == 1.25 && sentHours?["description"] as? String == "Practised headings." && sentHours?.count == 2
      && SessionUpdateRules.hoursPayload(off) == nil && SessionUpdateRules.hoursPayload(nil) == nil,
      "only switched-on rows are sent: a goal with its id, status, percent and note and where it stood when drafted (so newer progress is kept), a task with its title and due date, the hours with their description")
var changed = goals; changed[1].note = "Another note."
check(SessionUpdateRules.signature(goals: goals, tasks: tasks, hours: hours) == SessionUpdateRules.signature(goals: goals, tasks: tasks, hours: hours)
      && SessionUpdateRules.signature(goals: goals, tasks: tasks, hours: hours) != SessionUpdateRules.signature(goals: changed, tasks: tasks, hours: hours)
      && SessionUpdateRules.signature(goals: goals, tasks: tasks, hours: hours) != SessionUpdateRules.signature(goals: goals, tasks: tasks, hours: nil)
      && SessionUpdateRules.drafted(goals: 0, tasks: 0, hours: nil, hoursNote: nil, updatesNote: "These notes are long.") == " These notes are long.",
      "a retry of a saved note can tell that its goal, task or hours rows changed; Generate says when long notes got no drafts")
let refused = ["goal_pct_2": "Goal 2 percent complete: enter a whole number from 0 to 100.", "subject": "Subject: required"]
let tied = SessionUpdateRules.refusal(refused, goalRows: [1, 3], taskRows: [])
let dueTied = SessionUpdateRules.refusal(["task_due_1": "Task 1 due date: enter a valid date."], goalRows: [], taskRows: [2])
let hoursTied = SessionUpdateRules.refusal(["hours": "Hours: no more than 24."], goalRows: [], taskRows: [])
check(tied?.field == "Goal 3 percent complete" && tied?.message == "Goal 3 percent complete: enter a whole number from 0 to 100."
      && dueTied?.field == "Task 2 due date" && dueTied?.message == "Task 2 due date: enter a valid date."
      && hoursTied?.field == "Hours worked" && hoursTied?.message == "Hours worked: no more than 24."
      && SessionUpdateRules.refusal(["subject": "Subject: required"], goalRows: [1], taskRows: [1]) == nil
      && SessionUpdateRules.refusal(["goal_pct_9": "x"], goalRows: [1], taskRows: []) == nil,
      "the server numbers the rows it was sent; its refusal is put on that row's own field on the form, and any other refusal is left to the form")
check(SessionUpdateRules.drafted(goals: 2, tasks: 2, hours: 1.25, hoursNote: nil) == " Progress drafted for 2 goals. 2 follow-up tasks drafted. 1.25 hours suggested."
      && SessionUpdateRules.drafted(goals: 1, tasks: 1, hours: nil, hoursNote: "Hours are already logged.") == " Progress drafted for 1 goal. 1 follow-up task drafted. Hours are already logged."
      && SessionUpdateRules.drafted(goals: 0, tasks: 0, hours: 1, hoursNote: nil) == " 1 hour suggested." && SessionUpdateRules.drafted(goals: 0, tasks: 0, hours: nil, hoursNote: nil) == "",
      "Generate says once what else was drafted: the goals, the tasks, and the hours or why there are none")
let lines = SessionUpdateRules.readableLines(["goal_updates": sentGoals, "tasks": sentTasks, "session_hours": sentHours!, "subject": "x"])
check(lines == ["Goal progress: In Progress, 15%", "Task: Call the counselor", "Hours: 1.25"] && SessionUpdateRules.readableLines(["subject": "x"]).isEmpty,
      "an offline entry lists the goal progress, tasks and hours that go with its note")
'''
with tempfile.TemporaryDirectory(prefix='cms-su446-') as _su_tmp:
    (Path(_su_tmp) / 'main.swift').write_text(_su_run)
    # 4.49.0: with the one comma rule the hours are read by (TypedNumber, CaseManagementApp.swift).
    (Path(_su_tmp) / 'Rules.swift').write_text('import Foundation\n' + swift_decl((root / 'ios/Sources/CaseManagementApp.swift').read_text(), 'enum TypedNumber') + '\n' + _su_rules)
    subprocess.run(['swiftc', '-module-cache-path', str(Path(_su_tmp) / 'm'), str(Path(_su_tmp) / 'main.swift'), str(Path(_su_tmp) / 'Rules.swift'),
                    '-o', str(Path(_su_tmp) / 't')], check=True)
    _su_ran = subprocess.run([str(Path(_su_tmp) / 't')], capture_output=True, text=True)
    print(_su_ran.stdout, end='')
    static_check(_su_ran.returncode == 0 and _su_ran.stdout.count('PASS: ') == 8,
                 '4.46.0: the rules of the drafts a note carries (goal progress, follow-up tasks, hours), run')

_su_form = _su[_su.index('// MARK: - Note form rows'):]
_su_gen = swift_func(_su_view, 'private func generate() async')
_su_save = swift_func(_su_view, 'private func save() async')
static_check('if updatesOffered {\n                genBody["updates"] = true' in _su_gen
             and 'if attachTrackId > 0 { genBody["track_id"] = attachTrackId }' in _su_gen
             and 'genBody["duration_seconds"] = attached.durationSeconds' in _su_gen and 'genBody["recorded_at"] = attached.recordedAt' in _su_gen
             and 'private var updatesOffered: Bool { editNote == nil && addendumParent == nil }' in _su_view
             and 'let goalUpdates: [GenGoalUpdate]?' in _su_api and 'let tasks: [GenTask]?' in _su_api and 'let hours: GenHours?' in _su_api and 'let hoursNote: String?' in _su_api,
             '4.46.0: Generate structured note asks for the drafts on a new note only, with the note\'s track and the recording\'s length and day; every new reply key is optional, so an older server still decodes')
static_check('if !goalRows.isEmpty { payload["goal_updates"] = SessionUpdateRules.goalPayload(goalUpdates) }' in _su_save
             and 'if !taskRows.isEmpty { payload["tasks"] = SessionUpdateRules.taskPayload(genTasks) }' in _su_save
             and 'if updatesOffered, payload["recording"] != nil, sessionId == nil, attachTrackId > 0, let hours = SessionUpdateRules.hoursPayload(hoursDraft) {\n                    payload["session_hours"] = hours' in _su_save
             and _su_save.index('payload["goal_updates"]') < _su_save.index('api.call("add_note"') < _su_save.index('api.enqueue("add_note", body: payload')
             and _su_save.index('SessionUpdateRules.problem(goals: goalUpdates, hours: hoursDraft)') < _su_save.index('var payload')
             and 'SessionUpdateRules.refusal(refusedFields, goalRows: goalRows, taskRows: taskRows)' in _su_save
             and 'if let more = result.updatesSummary?.trimmingCharacters(in: .whitespacesAndNewlines), !more.isEmpty {' in swift_func(_su_view, 'func noteSavedMessage(_ result: SaveAck) -> String')
             and 'lines.append(contentsOf: SessionUpdateRules.readableLines(obj))' in _su_api
             and '+ [updatesOffered ? SessionUpdateRules.signature(goals: goalUpdates, tasks: genTasks, hours: payload["session_hours"] != nil ? hoursDraft : nil) : ""]' in _su_save
             and 'let updatesNote: String?' in _su_api and 'updatesNote: r.updatesNote)' in _su_gen,
             '4.46.0: the reviewed goal progress and tasks are sent with the note (and kept with an offline save); hours go only with a recording, a track and no scheduled session; a refusal lands on its row; the saved message and the offline entry say what went with the note')
static_check(_su_form.count('.helpInLabel(') == 3 and _su_form.count('.accessibilityInputLabels(') == 3
             and 'Text(goal.goal).accessibilityHidden(true)' in _su_form
             and 'ForEach(goalStatuses, id: \\.self) { Text($0).tag($0) }' in _su_form
             and 'errorName: "Goal \\(number) percent complete"' in _su_form and 'errorName: "Hours worked"' in _su_form
             and 'TypedDateField("Task \\(number) due date", day: t.due, entries: entries, allowsEmpty: true)' in _su_form
             and '.accessibilityHint(' not in _su_form
             and _su_form.count('.accessibilityAddTraits(.isHeader)') == 3,
             '4.46.0: each draft row is one switch that says what it does in its own name (no hint, no extra stop), with plain status choices, errors tied to its fields and a typed due date; each group has a heading')

# 4.49.0: the casework actions the apps gained (inc/api_449.php) and the paging of the lists that were cut.
_api_449 = php('inc/api_449.php')
_api_now = (root / 'public/api.php').read_text()
_actions_449 = ('closed_sessions', 'close_sessions_choices', 'close_sessions', 'homework_practice', 'homework_feedback', 'ai_homework_draft', 'doc_review_ack',
                'add_referral', 'invoice_preview', 'generate_invoice', 'portal_request_publish', 'portal_requests_close', 'note_versions', 'work_log_signature')
static_check(all("'%s' => '" % a in _api_449[_api_449.index('const API_449_PERMS'):_api_449.index('];', _api_449.index('const API_449_PERMS'))] and "case '%s': {" % a in _api_449 for a in _actions_449)
             and "const API_449_OPEN = ['ai_quality', 'ai_quality_rate'];" in _api_449 and "case 'ai_quality': {" in _api_449 and "case 'ai_quality_rate': {" in _api_449
             and '+ API_449_PERMS;' in _api_now and '?? api_449($action, $input, $userId);' in _api_now and "'add_referral', 'generate_invoice'];" in _api_now
             and "require_once __DIR__ . '/api_449.php';" in php('inc/core.php')
             and not re.search(r"case '(?:page_|pages'|admin_)", _api_449),
             '4.49.0: every casework action has its permission and its case, the two AI quality actions need only a sign-in, and the file is loaded, merged and dispatched')
static_check(all('api_449_paged(' in api_case(a) and 'api_449_page(' in api_case(a) and "' OFFSET ' . $pgOffset" in api_case(a)
                 for a in ('work_logs', 'goal_progress', 'equipment_detail', 'cohort', 'referrals', 'incidents', 'device_requests'))
             and "return ['total' => $total, 'limit' => $limit, 'offset' => $offset, 'more' => $offset + $count < $total];" in _api_449
             and "'has_signature' =>" in api_case('work_logs') and "'signed_name' =>" in api_case('work_logs')
             and "$client['time_zones'] = api_449_time_zones();" in api_case('client') and "'time_zones' => api_449_time_zones()," in php('inc/api_more.php')
             and "'can_publish' =>" in php('inc/api_parity.php') and "'can_bulk_close' =>" in php('inc/api_parity.php'),
             '4.49.0: the lists that were cut take offset and limit and say total and more; work entries say their signature; the client form gets its time zones; client requests say what can be done')
