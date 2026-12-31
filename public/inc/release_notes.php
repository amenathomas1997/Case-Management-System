<?php
// What's new for staff: one entry per release, newest first, as short plain-language
// bullets about what changed for a caseworker (not how). help.php lists every entry
// under "What's new"; index.php shows the current APP_VERSION's first bullet once,
// until the signed-in user chooses Got it (setting seen_release_{user id}).
// Keep the key equal to APP_VERSION when a release ships, or the Dashboard says nothing.
// Plain text only: the pages escape each bullet.
return [
    '4.49.1' => [
        'Android can now scan an equipment label: Scan an equipment label on the Equipment screen reads the QR code on an item\'s label with the camera and opens the item, as the iPhone does. The label is read on the phone; no picture is kept or sent. Android asks for the camera the first time you scan a label or choose Take a photo.',
        'In the iPhone, Mac and Android apps, an AI draft that still uses he, him, his, she, her or hers now shows which words to change on the older drafts too: Clean up with AI, Format with AI, the case summary, a report\'s personal message, barriers and recommendations, and the device justification. The website already did.',
        'The privacy notice now covers the Android app and what it asks to use. There is no database change. Install the new apps to get the app changes.',
    ],
    '4.49.0' => [
        'The iPhone, Mac and Android apps now open the pages that used to need the website. A new entry, Reports, billing and more, lists them: invoice payments, write-offs, voids and memos; the VR portal tracker; the period reports (analytics, business summary, funder, outcomes, agency, RSA, AT Act, attendance, capacity, custom reports and more) with their downloads; goal, assessment and letter libraries; curricula and the curriculum generator; equipment import and QR labels; your availability and credentials; and, for administrators, the audit log, trash, client merge and import, vendors, staff agreements and training. A page that makes a file (a spreadsheet, a ZIP, a PDF) downloads it in the app. The administrator parts of a page ask you to confirm it is you, as Administration does.',
        'New in the apps for daily casework: closed sessions, with filters; recording several ended sessions as no-show or cancelled at once; clients\' homework practice reports and your feedback on them; Draft homework from a session note; recording why a flagged note is acceptable; adding a referral; creating a draft invoice from a track; publishing a copy of records to the portal and closing several client requests at once; earlier versions of an edited note; Show more on long lists, so nothing is cut off; who was present and absent at each Pre-ETS session; a subject for the note written with logged hours; rating AI answers; and viewing the signature on a work entry. The client\'s file, an invoice and the evaluation report can be downloaded from their own screens. On the iPhone, Scan an equipment label opens the item from its QR code.',
        'Recording. On the Mac, a call recording no longer dies when a Bluetooth headset such as AirPods is both the microphone and the speaker: the Mac records with its own microphone and says so in the consent question. The iPhone and Android do the same, name the microphone, and say when it changes. On the website, you are told when the call\'s sound stops arriving and when the browser stops recording by itself. Android says when a recording was cut short, and keeps Write the note after one note is saved.',
        'Hours. A recording\'s note takes the client\'s only active track by itself, and choosing a track later still suggests the hours. The website\'s own recorder now suggests hours too. A second recording on the same day is offered its own hours and tells you what is already logged that day. Each track on a client\'s page says its hours logged, authorized and remaining. Log hours in the apps starts with an empty Hours box.',
        'Fixes in the apps. Goal progress, tasks and suggested hours are kept with an unsaved note. Android no longer says Saved when the server\'s answer cannot be read, names the recordings that signing out deletes, and marks a session completed without signal. Warnings are kept when an offline entry is sent later. Session times follow the device\'s time zone on every app, moving a session keeps the right time, and a client\'s time zone can be set. Numbers typed with a comma are refused with one clear sentence instead of being read wrongly.',
        'AI drafts everywhere now say "the client" and "the clinician", never he or she: progress reviews, intake, suggested goals, device recommendations, case briefings, AT service drafts, risk flags and caseload answers join notes, reports and letters. Also fixed: dates typed with next year\'s number say they cannot be in the future; hours already invoiced count when a session is completed; and "A task was added" is said only when one was. There is no database change. Install the new apps to get the app changes.',
    ],
    '4.48.2' => [
        'Reports and letters drafted with AI now also say "the client" and "the clinician", never he, him, his, she, her or hers. This covers progress and final report cover notes, barriers and recommendations, the outcome, funder and business summary narratives, worksite recommendations, the device justification of need, the AT evaluation report, the case summary, every kind of letter and the authorization amendment request. Where a draft fills in the client\'s name, the name is kept; a letter written to the client still says "you".',
        'If a draft still uses one of those words, the AI is asked again; if any are left, you are told which to change before you use it. There is no database change. The apps get the new drafts from the website; they show the warning for evaluation reports, worksite recommendations, letters and the amendment request now, and for the rest after their next update.',
    ],
    '4.48.1' => [
        'Case notes drafted with AI now always say "the client" and "the clinician", never he, him, his, she, her or hers. This covers Generate structured note, notes from a recording, Format with AI and Draft with AI. If a draft still uses one of those words, the AI is asked again; if any are left, you are told which to change before saving.',
        'An assessment date in a later year now says the date cannot be in the future, instead of asking for a valid date. There is no database change and no app change.',
    ],
    '4.48.0' => [
        'Session recording is safer and tells you more, on the Mac, iPhone, Android and the website. Cancel, or Stop while the notice is spoken, now stops a recording before it starts. If no sound comes from the microphone for a minute, you are told once. After the computer sleeps, a recording stays paused until you choose Resume, and the time asleep is not counted.',
        'When a recording stops by itself, the reason stays on screen. A recording cut short when the app or computer stopped is announced when you open the app again. If part of a long recording had to be shortened to fit, the drafted note says so.',
        'On the Mac, the consent question names the microphone, and you are warned when it is a Bluetooth headset, which lowers the quality of everything you hear in it. If the sound device changes, the Mac keeps trying the microphone for 10 seconds. On the website you can choose the microphone, and recording is offered only in Chrome and Edge.',
        'Signing out of the website deletes the recordings kept in that browser, as signing out of the apps does. If any has no saved note, you are asked first. Being signed out for inactivity does not delete them.',
        'Android keeps finished text, says when only part of a recording is text, and checks free space properly. The voice assistant does not use the microphone while a session is being recorded. There is no database change. Install the new apps to get the app fixes.',
    ],
    '4.47.2' => [
        'AI features that gave an empty or cut-off answer work again. With a current Claude model, progress reviews, case briefings and other short AI answers could stop before anything was written, on the website and in the apps. The AI now has room to finish. If it ever does run out of room, the message says so.',
        'There is nothing to set up and no database change. The iPhone, Mac and Android apps need no update for this.',
    ],
    '4.47.1' => [
        'Start a session recording from the training track. On a track, under Case notes for this track, choose Record this session: the recording and the note drafted from it belong to that track, and the note form opens with the track already chosen. The button on a client\'s Add a note form is still there, for general notes.',
        'The recording does not log hours. Log them on the track under Record a session, as before. Website only: there is no database change, and the iPhone, Mac and Android apps are unchanged apart from their version number.',
    ],
    '4.47.0' => [
        'Record a session on the website. On a Windows computer or a Mac, in Google Chrome or Microsoft Edge, open a client\'s Add a note form and choose Record this session. Record the room with the computer\'s microphone, or a call on that computer (Zoom, Teams, FaceTime, Remote Incident Manager or another program) together with your microphone. You confirm each time that everyone agreed. When you stop, the computer turns the speech into text, and Write the note opens the note form with a drafted note for you to read, fix and save.',
        'The audio never leaves your computer. It is kept in that browser, encrypted, for 30 days and then deleted; the website gets only the text, when the note is drafted. Recordings in this browser lists what is kept, to play, write up or delete. Wear headphones on a call and whenever a screen reader is on.',
        'Administrators: recording on the website needs the speech files, installed once from the AI assistant page (about 102 MB, downloaded by the website and checked file by file). The iPhone, Mac and Android apps are unchanged apart from their version number.',
    ],
    '4.46.0' => [
        'One note now updates the rest of the session\'s paperwork. When you choose Generate structured note, from a recording or from your own rough notes, the AI also drafts progress on the client\'s open goals (status, percent and a short progress note) and follow-up tasks for you. Each draft is listed under the note with a tick box or switch: change it, or turn it off, before you save. Nothing is recorded until you save the note, and what you left on is saved with it.',
        'In the iPhone, Mac and Android apps, a note drafted from a recording also suggests the session\'s hours: the recording\'s length to the nearest quarter hour, on the day it was recorded, logged on the note\'s training track when you save. Hours are not suggested for a scheduled session\'s note (completing the session logs those), or when the track already has hours for that day; the form says why. If the hours cannot be logged, the note is still saved, you are told why, and a task is added to your tasks so they are not forgotten.',
        'As before, only the text of your notes or the transcript goes to the AI, never the audio, and every draft is yours to check.',
    ],
    '4.45.0' => [
        'Practice quizzes: write a short quiz for a client, or have the AI draft one from a skill, a lesson or your session notes. You read and tick every question before the quiz can be assigned. The client takes it in the client portal, as many times as they like until you close it, and sees the score and the right answers. You read every attempt on the client\'s record; a score never sets a competency level by itself. Quizzes are on the website and in the iPhone, Mac and Android apps.',
        'Administration in the apps: administrators can change every setting and run Software update from the iPhone, Mac and Android apps. Before a change the app asks for your password and a code, or a fresh Microsoft sign-in. Stored keys and passwords are never shown or sent to the app.',
        'Accessibility: fixes on the website and in all three apps from two rounds of WCAG 2.2 AAA review. Help is part of each control\'s name, errors are gathered in one summary that takes focus and are tied to their boxes, confirmations name the item, results are said once, dates the apps write out use full month and weekday names (text that was saved or sent earlier, such as an alert, keeps its short date), and every action has a button you can reach without the rotor or a custom action.',
        'Mac app: for people who use the keyboard without VoiceOver, Tab is built to reach the buttons inside a list row (arrows move along the row, Space or Return presses, Escape goes back to the rows); this is checked by an automated test, not yet by a person. With VoiceOver the buttons are reached with the VoiceOver keys as before. Forms scroll instead of being cut off, locking keeps open sheets and what you typed, Go Back asks before unsaved work is lost, and there is an Actions menu, a Text size setting (five steps, applied the next time the app opens), the voice assistant and a Today widget. The Mac guide lists every shortcut.',
        'Android app: record a session and turn it into a case note, under the same rules as the iPhone: everyone\'s agreement is confirmed each time, speech is turned into text on the phone, and the audio stays only on the phone for 30 days. Also new: reminders, launcher shortcuts, a Today widget and a hands-free voice screen. One recording can be up to 6 hours long on every device.',
        'The iPhone, Mac and Android apps and the website now offer the same things, and the apps follow one offline rule: the 30 most recent client records are kept for 14 days.',
        'Time limits are stated: sign-in pages, emailed links and codes say how long they last. The website now keeps sign-in sessions in its own private folder.',
    ],
    '4.44.1' => [
        'Mac app, with VoiceOver: a client\'s record no longer opens Documents to sign, Scored assessments, a service track or anything else just because VoiceOver moved onto it. This was the fault 4.44.0 set out to fix; it was fixed in the Clients list but not inside a record or on other screens opened from a list. Press VO-Space or Return to open the item you are on.',
        'Mac app: a client\'s Documents and Homework no longer sit at "Loading" until you scroll to them, and a document is no longer read as a note (or a goal as an expense, and so on) when the two happen to share a record number. Each row now reads as what it is, with its own buttons.',
    ],
    '4.44.0' => [
        'The Mac app works much better with VoiceOver and the keyboard. Arrowing through Clients and other lists no longer opens the first item: press Return (or VO-Space) to open the one you are on, and Command-[ to go back to the list, on the same row. Search results open their client, and the client record reads straight through without jumping to another screen.',
        'Also on the Mac: section titles are headings, each sheet says its name, Return signs in, Command-Return sends a message, Command-N adds a new item, the Recording menu pauses and stops a recording, and a list row reads as one item with its buttons beside it. Locking after 2 minutes away keeps your place and what you typed, unless a sheet was open. The iPhone, Android and the website are unchanged.',
    ],
    '4.43.0' => [
        'Dates and times in the iPhone, Mac and Android apps are now typed boxes that work well with VoiceOver and TalkBack, in place of the calendar and wheel pickers. Type a date as 12/8/2026, 12/8/26, 12/8, Dec 8 2026 or today, yesterday or tomorrow, and a time as 2:30 PM, 230p, 2 pm, 14:30 or noon. Each box says its format in its name and shows the date as 12/08/2026.',
        'If a box can\'t read what you typed, or the date is outside what the form allows, the error is tied to that box and said once, and the form won\'t save until it is fixed. A time without AM or PM is never guessed. Optional dates are one box you can leave empty, and a date with a time is two boxes. Nothing changes on the website.',
    ],
    '4.42.0' => [
        'Record sessions in the Mac app: an in-person session with the Mac\'s microphone, or a call on the Mac with your microphone and the call\'s sound, from Zoom, FaceTime, Microsoft Teams, Remote Incident Manager (with its voice conversation setting on), a browser or any other app. The transcript says which lines are yours ("Staff member") and which are the others on the call.',
        'As on the iPhone, you confirm everyone agreed before each recording, the Mac turns speech into text on the Mac itself, the audio stays only on that Mac for 30 days, and only the text goes to the AI when you make the note. The first call recording asks for the Mac\'s System Audio Recording permission. A menu bar item, the Dock and the lock screen let you stop a recording at any time.',
        'Administrators can give a Mac app download page on Phone apps, so their own Mac app points staff to it when a newer version is out.',
    ],
    '4.41.0' => [
        'A Mac app for the whole system, built from the same code as the iPhone app: a sidebar with every section, menus and keyboard shortcuts (Command-F to search, Command-R to refresh), Touch ID or your Mac password to unlock, signing documents with the trackpad or mouse, and Choose a file for photos and documents. It works fully with VoiceOver and the keyboard.',
        'The Mac app is a direct download, signed and checked by Apple; your administrator gives you the link. Phones and Macs signed in to the app are listed on My Account, and a lost Mac can be signed out or wiped the same way as a phone. Recording sessions on the Mac comes in the next release.',
    ],
    '4.40.0' => [
        'Record a session in the iPhone app and turn it into a case note. Before recording you confirm that everyone on the session agreed to be recorded; the app can say "This session is being recorded for case notes." The iPhone turns the recording into text on the phone itself, so the audio never leaves it, and the text goes into the session notes box for Generate structured note and your own edits.',
        'Recordings stay only on the iPhone that made them and are deleted after 30 days; "Recordings on this iPhone" in Account lets you play one, write its note or delete it. The saved note says it was drafted from a recording and who confirmed everyone agreed. An administrator turns recording on in AI assistant settings.',
    ],
    '4.39.0' => [
        'Sign in with Microsoft in the phone apps, as on the website. The app opens Microsoft\'s own sign-in page, Microsoft asks for your password and your organisation\'s own checks, and the website hands the sign-in back to the app that started it. Nothing changes in the Microsoft setup.',
        'The website\'s rules apply in the app too: a deactivated account, someone outside your organisation and a browser handed to a client are refused with the website\'s own words.',
    ],
    '4.38.0' => [
        'Billing in the phone apps, as on the website: invoices with paging, filters by agency, month, number or client, what is owed and past due, unbilled work, marking several drafts submitted at once, and each invoice opened as an accessible page; the outstanding summary by agency.',
        'Also in the apps: incoming authorization emails (read, start the track, or dismiss), booking several sessions at once with a preview, making the Zoom or Teams link while booking, the counselor portal, contracts (budget, close or reopen, notes, removing entries), access bookings, utilization with the website\'s periods, service profitability, data quality and the documentation audit.',
        'On the website, a new contract can have notes, weekly repeats go up to 52 weeks, and the documentation audit\'s all-clear no longer ends with an emoji that screen readers read aloud.',
    ],
    '4.37.0' => [
        'Services and reports in the phone apps, as on the website: the evaluation report with its AI narrative, emailed signed to the counselor; letters (all seven) with AI drafts, saved to the client\'s documents or kept as a case note; amendment requests recorded as sent with VR\'s reply; releases on paper and withdrawals; the privacy notice; and the client timeline.',
        'Equipment and services: mark an item in repair, back in service or retired; new items with AT Act type, purchase date and useful life; device requests with deny and cancel reasons, the justification letter and AI-drafted justifications; worksite recommendations and suggested goals with AI; assessment templates and attachments; referral filters; cohort coordinators, dates and notes; instructor matches; and the knowledge base, translation and accessible documents as on the website.',
        'On the website, the device-request justification and letters now have AI draft buttons, and a new cohort can have notes.',
    ],
    '4.36.0' => [
        'Your day in the phone apps, as on the website: Today, My tasks and Your week on the dashboard, the website\'s banners for agreements, training and credentials, task search and filters, editing, deleting and completing several tasks at once, alerts that open what they are about (with Undo), message previews and unread counts, and the full Compliance list.',
        'Safety and your account in the apps: see the phones signed in to your account and sign one out or report it lost and wiped, report a privacy incident, set your mobile number and how alerts reach you, remove a passkey, set My availability, and see your calendar and meeting connections. Signing in shows the Microsoft option and a link to reset your password.',
        'On the website, administrators are now told when a client signs in person, as they already were for signing from an emailed link, and the Schedule has a Check in button.',
    ],
    '4.35.0' => [
        'Field casework in both phone apps: book a group session and record its attendance (one note per client who attended), choose the goal worked on and the service delivered when completing a session, offer times on a client request, and use Move, Cancel the series and Cancel the whole group as visible buttons.',
        'Clients in the apps: list filters (status, caseload, type, agency, school, office) that follow your choice on the website, preferred language, vision and the On Hold return date on the client form, more of the record shown, and the after-closure work: email the survey again, enter survey answers taken by phone, and record the follow-up checks.',
        'Android also gets tech assessments, older notes on request, the full note editor (track, Generate structured note, homework details) and homework editing.',
    ],
    '4.34.0' => [
        'The iPhone and Android apps now give the same results as the website. Completing a session credits the hours to its instructor (a group sitting is billed as a group), a session can be completed when hours were already logged that day, a progress report covers the period since the last one with barriers, recommendations and AI drafts, and loans use your usual loan period.',
        'Notes, clients and tracks: section text is never lost, Android can edit a note or add an addendum, the client form has date of birth and IPE dates on both apps, a possible duplicate client is stopped until you say it is a different person, and track edits offer Who pays and the authorized amount.',
        'Also matching the website: your own incident types, consents that end at 18, the AI tools and Translate, closing a client request, reopening a device request, invoice submitted dates, utilization, and the wording of messages. Android now locks with your fingerprint, face or phone PIN, as the iPhone does.',
    ],
    '4.33.0' => [
        'Your sessions can now go to a calendar of three kinds, chosen on My Account, My calendar: your Microsoft account (a work account, or a personal Outlook.com one), a CalDAV calendar (iCloud, Nextcloud, a cPanel email account\'s calendar, Fastmail) or a Google calendar you share with the system\'s service account. Sessions are added, moved and removed as they change here, and the calendar\'s busy times keep bookings away, as before with Outlook.',
        'Test the connection on My Account says which account or calendar is reached and how many busy times it holds in the next 7 days. A wrong password, a calendar not shared with the service account, or a Microsoft connection that ended is said in plain words.',
        'A Microsoft connection refused part-way (the app removed, or a sign-out everywhere) is renewed once and the calendar work tried again. Administrators choose on Settings, Online meetings, whether staff connect work accounts, personal Microsoft accounts, or both.',
        'iPhone app: Generate structured note now works from a rough note typed or dictated into the note itself, as the website does, instead of waiting for the separate raw-notes box. A reply from the AI with nothing in it is refused instead of showing four empty sections. The fix is in the app source in this release; it reaches phones with the next app build.',
    ],
    '4.32.1' => [
        'The community referral form can now be opened with answers already chosen, so a person coming from a "Is my training free?" checker on your website doesn\'t answer the same questions twice. The agency case and monthly income answers are picked for them, and they can still change anything before sending.',
    ],
    '4.32.0' => [
        'Zoom and Microsoft Teams connections keep working: they are renewed every day, so they no longer end when you go a while without making a meeting link. If Zoom or Microsoft ends one anyway (for example, the app was removed there), My Account says so with Connect again, and you are told once.',
        'When a meeting link cannot be made, the reason is in words (for example, a Microsoft account without Teams, or Zoom being busy), and a connection refused part-way is renewed and tried again. A session moved more than 25 days later gets a new link, because a single Zoom or Teams meeting expires some weeks after its time.',
        'Disconnecting Microsoft also turns off Outlook calendar sync first, removing the session events it added. Disconnecting Zoom now reliably withdraws the app at Zoom. Step-by-step guides for setting up Zoom and Microsoft 365 are in the project\'s ZOOM-SETUP.md and MICROSOFT-SETUP.md.',
    ],
    '4.31.1' => [
        'The software is now published as a plain product any organisation can install: it carries no organisation\'s name, logo or addresses. Your own name, icon and branding stay as you set them under Settings. Everyone is signed out once after this update, and an iPhone home-screen widget may need adding again.',
    ],
    '4.31.0' => [
        'Confirm a session, then write its note: once you mark a session completed (on the website or in the phone apps), you land straight in the case note for that client, with the training track and the subject "Session on" its date already filled in. The small session-note box on the completion step is gone, so there is one place to write the note.',
        'Group sessions: after completing a group, you write one note per client who attended, moving to the next client each time you save ("Next: Jane Doe, 2 of 4"), with Skip for now.',
        'If you leave without writing the note, the session says "Note not written yet" with Write it now, it is listed under Notes to write on your dashboard and in the apps, and a task reminds you the next business day. Saving the note clears both.',
    ],
    '4.30.0' => [
        'An accessibility review of the whole system, with every finding fixed. After you save, the result or the reason it was refused is now read out every time, instead of sometimes being skipped. Help for each date and time field is part of its label, so there is no extra stop after it, and the Text size and spoken-loudness lists no longer speak on every arrow press.',
        'Clearer forms: required fields are marked for screen readers too, refused saves name every field that needs attention, and lists are plain names (the Schedule shows only the chosen client\'s tracks). Note links and headings include the date, so notes with the same subject are told apart.',
        'For clients and agencies: Spanish speakers get the referral decline email and session reminders in Spanish, and the client portal reads dates and times in Spanish. Invoices and reports sent as PDF now carry a link to an accessible copy the agency can open without signing in. The phone apps announce each screen, take you to errors, and explain a button instead of leaving it dimmed.',
    ],
    '4.29.0' => [
        'A third full code review was done and every finding fixed. Booking a session now warns when the instructor already has a session at that time, and you approve it before it is booked. Editing a track or a note, on the website or in the phone apps, can no longer overwrite a colleague\'s newer change.',
        'Reports that count work for a funding agency (the agency billing summary, funder report, RSA-911, agency scorecard and analytics) now count only work that agency pays for: private-pay and no-charge work is no longer counted as VR work. A renamed agency is listed once.',
        'Safer sign-in and recovery: a person whose account was switched off can no longer get back in through Microsoft, and after handing a device to a client to sign, signing back in needs your password or a fresh Microsoft sign-in. If the private key file is ever lost, System health has a step to start over safely.',
    ],
    '4.28.0' => [
        'A second full code review was done and every finding fixed. Two people editing the same client, track or worksite assessment can no longer overwrite each other: the second save is refused, names what the other person changed, and keeps your own typing. The phone apps do the same.',
        'Saving or sending again after a lost connection in the phone apps no longer makes a second client, session, report or record. Spanish signing in the apps now speaks every button and message in Spanish, and an open form in the Android app survives turning the phone.',
        'Help text on forms is now part of each field\'s label, so screen readers read it with the field instead of as a separate line. QuickBooks can no longer count a payment twice, and a client who picks an offered new time now gets the instructor and place that were offered.',
    ],
    '4.27.0' => [
        'A full code review was done and every finding fixed. If you use an authenticator app, sign-in now always asks for its code (or a passkey): emailed codes no longer work for your account. A first Microsoft sign-in is matched to your account by email only for members of your own organization; anyone else connects Microsoft once from My Account.',
        'Safer records: merging clients keeps a legal hold and more details (VR case number, plan, vision, language and time zone); two people saving the same client at once can no longer overwrite each other; a closed referral cannot be converted; and nothing on hold can be deleted from the trash.',
        'A phone reported lost is told to wipe itself every time it connects until it confirms, even after a password reset. QuickBooks no longer imports a payment twice, and payments in QuickBooks are voided there. Session reminders, the client portal, the VR counselor portal and the phone apps had many smaller fixes.',
    ],
    '4.26.0' => [
        'Sign with no signal: in the iPhone and Android apps, prepare a document to sign while you have a connection, then have the client sign it in their home even with no signal. The signature is kept safely on the phone and sent, with the time it was signed, as soon as the phone is back online.',
        'The Android app now has everything the iPhone app has: work logs (with corrections), goals and goal progress, progress reports, equipment details, service and reservations, the AI case briefing, and help and privacy.',
        'Both apps were checked with automated accessibility audits on every new screen, including the largest text sizes, and the Android app is now tested against the server\'s real replies on every release.',
    ],
    '4.25.0' => [
        'Sign in person: on a client\'s Documents to sign, choose Sign here now and hand over your phone, tablet or computer. The client reads the document and signs by typing their name (and, in the apps, can also draw a signature). Nothing is emailed.',
        'The iPhone and Android apps catch up with the website: offices, custom fields, the closure details and technology outcomes, files with messages, sharing documents with the client or counselor, documents to sign, release of information requests and loan purposes. The Android app also gains guardian consent, portal links, status history and the guardian, school and plan fields.',
        'Two new reports (Reports): Referral deadlines, how referrals met each agency\'s deadlines to contact and assess, with each one late or overdue; and the Agency scorecard, one agency on one page for contract renewals: referrals, services, authorizations, billing and outcomes.',
        'Virus scanning of uploaded files with ClamAV, when your server has it (Settings, Security). Accessibility is now checked in a real browser on every change.',
    ],
    '4.24.0' => [
        'Files with messages: clients can attach a file to a message on their portal, VR counselors to a message about a client on theirs, and you to a reply in Messages (a new file, or one already on the record). On a client\'s Documents tab, Share with client and Share with counselor put any document on their portal; the counselor portal lists the files shared with them. Every upload is now checked to be the kind of file its name says.',
        'Closing a case now records the devices recommended, the devices the client got, and whether they use them, started from the device requests. The Outcome report counts them with employment and wage at closure, and the RSA-911 download has the closure details.',
        'Custom fields (Administration, Custom fields): build your intake form with fields of your own on client records (text, number, date, a choice from a list, or yes or no), optionally required, and optionally asked on the public referral form, with a Spanish label. Answers on a referral are carried to the client when it is accepted.',
    ],
    '4.23.0' => [
        'VR portal (Invoices, VR portal): what is still to do in the VR agencies\' own portals. Authorizations to accept, invoices to enter as payment requests (with a spreadsheet to enter them from), requests the agency rejected, and requests waiting to be paid.',
        'Documents to sign (on each client\'s page): email consent to services, an equipment loan agreement or any document of your own. The client or guardian signs by typing their name, the signed words are kept, and a signed loan agreement records their acceptance of the loan.',
        'Referral deadlines per agency (Funding agencies): how many business days each agency gives you to contact a new referral and to hold the first assessment. Tasks are due by them, and the referral list says when each one must be contacted by.',
        'An accessibility statement (linked from the privacy notice), and a full accessibility conformance report in the VPAT format, published with the software.',
    ],
    '4.22.0' => [
        'Offices (Administration, Offices): add your locations, each with its address, phone and time zone. Put staff in an office on their user page and clients on their edit page; a new client starts in your own office. The client list and the Schedule\'s upcoming sessions can show one office, and the client download has an Office column. A client with no state on record gets reminders and texts in their office\'s time zone.',
    ],
    '4.21.0' => [
        'The AT Act report (Reports): device demonstrations, short-term device loans and device reuse for a federal fiscal year, in the categories of the AT Act Annual Progress Report, on screen or as a spreadsheet. Lending a device now asks why it is lent and who borrows it; each device can have an AT Act type; demonstrations are recorded under AT services, Device demonstrations.',
        'QuickBooks Online (Administration, QuickBooks): connect your company, and each morning submitted invoices go there, to the funding agency (or the private-pay client), with lines for hours, mileage and expenses; payments recorded in QuickBooks come back as payments here.',
    ],
    '4.20.0' => [
        'Your sessions in your Outlook calendar (My Account, Outlook calendar): added, moved and removed as they change here, every ten minutes and at once when booked, moved or cancelled. Your other Outlook appointments count as busy, so no session is offered, booked or moved over them. Moving or deleting a session\'s event in Outlook tells you to change the session here; Outlook alone never changes a session.',
        'Clients can book their own sessions in the portal: set the hours you take sessions on My Availability, and an administrator turns self-booking on there (length, notice, how far ahead, how many at once). A time is offered only when you are free in the system and in Outlook, and the client\'s authorization covers it. You are told of each booking.',
        'Scheduling a session at a time your Outlook calendar shows busy asks you to approve it first, as an authorization question does.',
    ],
    '4.19.1' => [
        'Check for updates now works on a site set up before the update setting existed: it checks this system\'s GitHub releases unless updates are set to off. Administration no longer shows an old check as current: it says when the last check was (in your time zone) and when one failed.',
        'Software update now also updates the scheduled jobs on sites whose jobs folder was set up before the installer wrote its settings file.',
    ],
    '4.19.0' => [
        'Each client\'s state is now asked for: on the client form, the referral form and in the phone apps. It sets the time zone their reminders and texts follow. Data quality lists current clients who still have none.',
        'Page errors are recorded (where they happened, never what was on the page) and the watchdog emails them within the hour; System health lists the last 7 days.',
        'Check for updates now says when checking is off, and how to turn it on, instead of saying the server could not be reached.',
        'Your organisation\'s main time zone has its own place at the top of Settings, and System health names it. Every date and time follows it, including when updates were last checked, which now shows the zone (for example CDT).',
    ],
    '4.18.0' => [
        'One-button updates: set "Where to check for new versions" to github (Settings, Updates), and Administration, Software update downloads the newest release from GitHub, checks the publisher\'s signature, backs up the files it replaces, applies the database changes and installs it, putting everything back if a step fails. New installations are set up this way.',
        'Phone apps (Administration): download your own Android and iPhone apps\' source, already set to your name, icon, app ID and this server, with the steps to build them and hand them to your staff through Google Play, TestFlight or a direct download.',
        'Texts to a client whose state is not on their record go only while it is daytime everywhere in the US (the record shows those hours in your own time zone), and their record says so; add their state to text them in their own daytime.',
        'The phone apps target Android 16 and are ready for Google Play and TestFlight.',
    ],
    '4.17.0' => [
        'Text messages through Twilio (Administration, Text messages, has the setup steps): session reminders a client can answer with C to confirm, R to reschedule or X to ask to cancel; texts when a session is booked, moved or cancelled; one text when homework is assigned; and replies that land in the client\'s message thread.',
        'Texts go only to clients who agreed to them at that number (recorded on the client\'s edit page, in the phone apps, or from the referral form\'s "OK to text"), only from 8 a.m. to 8 p.m. in the client\'s time zone, and carry a first name and a time, never case details. STOP and START are honoured at once.',
        'Messages: tick "Also send it as a text message" on the website or in either phone app. Staff can add their mobile number on My Account to get urgent alerts by text, at most one every 15 minutes and never with client details.',
    ],
    '4.16.0' => [
        'Staff training: an administrator writes a reading and a short quiz (Administration, Staff training; a starting privacy training is there to edit). Staff take it from My training on the website or in the phone apps; passing the privacy training records its yearly date.',
        'Client records can wait until required agreements and training are done: for new staff (the built-in choice), for everyone after a few days to catch up, or never (Staff training, Before client records open).',
        'Credentials: each person keeps their certifications and checks with expiry dates (My credentials); administrators see everyone\'s, and are reminded 60 days before one expires.',
        'The exit acknowledgement: from a user page, ask someone leaving to sign it before their account is switched off. And the Staff compliance report lists every agreement, training and credential, on screen or as a spreadsheet.',
    ],
    '4.15.0' => [
        'Staff agreements: an administrator writes the agreements staff must sign (Administration, Staff agreements; a starting confidentiality agreement is there to edit). Each staff member reads and signs their own by typing their name, from My agreements on the website or in the phone apps, and is asked again a year later or when the text changes. Each signed copy keeps the exact text signed, and Compliance lists anyone who still needs to sign.',
    ],
    '4.14.0' => [
        'The Android app (4.14.0) now has every screen the iPhone app has: the AI tools and AI help for each client (recommendations, progress summary, intake draft, case summary, cleaning up a note, and BIRP, PAIP or SOAP sections drafted from rough notes), the voice assistant, scored assessments, curriculum competencies, AT services, Pre-ETS programs, grants and contracts, bookings, device procurement, worksite accommodations, the knowledge base, the counselor portal, client portal requests, staff utilization, the documentation review, the client signature when completing a session or logging hours, and uploading documents.',
        'Interpreter and transport bookings made in the apps accept your own booking types from Lists and time limits.',
    ],
    '4.13.0' => [
        'The Android app (4.13.0) now does almost everything the iPhone app does: add and edit clients, training tracks with goals, progress and expenses, documents and homework, scheduling and moving sessions, referrals (assign, close, reopen, make a client), equipment loans and returns, device follow-ups, search, the pipeline, waitlist, compliance, invoices, incidents, and your password, authenticator app and calendar address. With no connection it shows the last saved copy of your clients, a client, the schedule and follow-ups, and keeps progress, expenses, follow-ups and homework to send later.',
    ],
    '4.12.0' => [
        'There is now an Android app, using the same sign-in and the same records as the website and the iPhone app. It covers the daily work: the dashboard, clients with case notes and logging hours, the schedule (check in, complete, no-show, cancel, join), tasks, alerts, referrals and messages, and it keeps entries made without a signal until it can send them. Ask your administrator how to install it.',
    ],
    '4.11.0' => [
        'Lists and time limits now also sets the client statuses (add your own; one starting "Closed - " counts as a closed case), how often automatic progress reports can be due (add a schedule such as Quarterly | 91 days), and extra referral sources on the public referral form (each is asked what Employer / other is asked). The pipeline shows every open status.',
        'The iPhone app (4.11.0) offers the same client statuses as the website.',
    ],
    '4.10.0' => [
        'Connect your own Zoom or Microsoft Teams account (My Account, Online meetings), and a remote session booked for you can get its meeting link made there: on Schedule a session, choose Make the meeting link, In Zoom or In Microsoft Teams. A weekly or multi-session series shares one link. An administrator first sets up Zoom and Microsoft on Settings, Online meetings.',
    ],
    '4.9.0' => [
        'Schedule several sessions at once (Session schedule, Schedule a session, More than one session): on several days each week until a date or for a number of weeks, on a list of dates (each can have its own time), or spread over the whole authorization until its hours are used. The sessions are listed for you to check before they are booked, as one series that can be cancelled together.',
    ],
    '4.8.0' => [
        'JAWS now reads each main menu link\'s short description as you move through the menu (it is part of the link), with no extra line or stop.',
        'The iPhone app (4.8.0) works without a signal for more things: expenses, goal progress, completing a task and completing homework are kept on the phone and sent when you are back online, each only once, as notes, hours and check-ins already were.',
    ],
    '4.7.1' => [
        'The main menu has a Referral form link under Clients, to make a referral for someone or share the form\'s link. The referral form is also linked from every page\'s footer and the sign-in page, and the tests now make sure it stays there.',
    ],
    '4.7.0' => [
        'Custom reports (Business analytics): build your own report from clients, training tracks and authorizations, hours and mileage, invoices, scheduled sessions or referrals. Choose the columns and filters (dates, status, staff, funding agency), group it to get counts and totals, download it as a spreadsheet, and save it, for yourself or shared, to run again.',
    ],
    '4.6.0' => [
        'Lists and time limits now also sets how many days ahead session and AT service reminders go out, and the windows the documentation review looks at. Pricing rules has a default mileage rate for new tracks (an agency\'s own rate comes first).',
        'The iPhone app (4.6.0) can be built by any organisation: its name, app ID and server are one block of build settings, and a build without a server asks for the organisation\'s web address at sign-in. Your own app is unchanged.',
    ],
    '4.5.0' => [
        'Lists and time limits now also covers client types, case note types, document categories, service types, primary technology, and equipment categories, conditions and maintenance types. You can add your own; the few the system relies on (such as VR and Pre-ETS) always stay.',
        'The iPhone app (4.5.0) offers the same lists as the website, read from your server each time you open it.',
    ],
    '4.4.0' => [
        'Lists and time limits (Administration) lets you change the choices forms offer: vision statuses, why a case or referral is closed, device request categories, incident and booking types, release of information choices, and the assessment and competency level names. Records keep any value you later remove.',
        'It also sets the percent of an authorization that triggers a warning (built-in 80), how many days count as expiring soon, when expiry alerts go out, the closure and device follow-up days, how long loans, counselor links, signing links, consents and releases last.',
    ],
    '4.3.0' => [
        'Everything that names your business is set on screen: the branding and app icon (Settings), who runs the service, your address, the laws you follow and whether the HIPAA section applies (Settings, Privacy notice), and the consent form\'s description of your services and an extra privacy section (Public wording), in English and Spanish.',
        'The system no longer has any one business built in, so other assistive technology businesses can run their own copy. Help has a new Administrator guide section, Making the system your own.',
    ],
    '4.2.0' => [
        'Pricing rules (Administration) puts every pricing rule on one page: the personal hourly rate, free training below a monthly income, a parent\'s income for a youth under an age you set, whether an open VR case is always billed at the VR rate, and who the referral form asks. Any business using the system can set its own.',
        'Each VR agency can have its own hourly and mileage rate (Funding agencies), for example $40 an hour for one state and $80 for another. A new VR track with no rate typed charges its agency\'s rate, and Pricing rules lists every agency\'s rate.',
        'The referral form asks people referring themselves whether they have an open VR case. Someone who does is quoted the VR rate, not free or the personal rate, and a new track for them starts as VR. Setting up free or personal-rate training for them shows a warning.',
    ],
    '4.1.0' => [
        'Referrals from VR agencies in other states. Administration, Funding agencies keeps each agency\'s state, its clients\' usual time zone, the email domains its authorizations come from, the vendor number it gave you, its payment terms and its billing address. Its invoices use them, and its authorization emails are recognised.',
        'Each client has a State and a Time zone on their edit page; the public referral form asks for the state. A client in another time zone gets their reminders, calendar invitations, portal and letters in their own time, and the schedule shows "Client\'s time" beside yours.',
    ],
    '4.0.0' => [
        'The voice assistant now answers common requests without AI: what is on today or this week, tasks due, unread messages and alerts, new referrals, open requests, unbilled work, unpaid invoices, expiring authorizations, a client\'s phone, status, next session, hours left, notes, goals and homework, and opening a client or page. It can also cancel a session or mark a no-show, after you confirm. Administrators can keep voice on with AI off.',
        'On My account, Email me about alerts: urgent ones (a client\'s request, message or call for help) at once and a daily count, a daily count only, or never (the starting choice). The email never names the client. Calendar subscriptions remind you 30 minutes before each session. Phone numbers and addresses are links to call and get directions.',
        'Bulk actions: mark several ended sessions No Show or Cancelled, several tasks done, several draft invoices submitted, or close several portal requests at once. Equipment loans record the item\'s condition going out and coming back, and who accepted it.',
        'iPhone app: My sessions only on the schedule, directions, open the client from a session, mark draft invoices submitted, equipment condition, client records readable offline, and a calendar subscription link.',
    ],
    '3.0.55' => [
        'New staff are emailed an invitation to choose their own password (leave the password empty when adding them). Each person\'s confidentiality agreement and privacy training dates are recorded on their user page and renewed yearly; Compliance and the daily tasks remind you, and flag accounts not used for 60 days. A person\'s user page lists what they still hold if they are leaving, and the transfer now also moves open AT records, equipment reservations, group programs and access bookings. Optionally, staff disabled in Microsoft 365 are switched off each night.',
        'Help has an Administrator guide: the scheduled jobs, renewing the email secret, people joining and leaving, misfiled email, permission groups, homework AI and privacy incidents. Administrators can import clients and open authorizations from a spreadsheet, checked row by row first.',
    ],
    '3.0.54' => [
        'Administrators can change settings on screen instead of in the server\'s config.php (Administration, Settings): the Microsoft Graph email details, the from, help and backup addresses, sign-in timeouts, the time zone and branding. PDFs now use your brand colour.',
        'Database upgrade (Administration) applies the database changes new files need, one step at a time, after you confirm there is a backup from today. The system checks for new versions every day and tells administrators.',
    ],
    '3.0.53' => [
        'Backups now go off-site every day, not once a week: Mondays carry every document, other days the database and the documents changed that week. Each Monday the system checks that the backup can be restored, and System health shows the result, with a Check the backup now button. Administrators find a step-by-step restore guide in Help, and the release has a restore script.',
        'System health can send you a test email, lists the recent emails (who they went to by kind, and whether they went, never addresses), and records when the Microsoft Graph email secret expires: administrators are warned 30, 14 and 7 days before. If email ever falls back from Microsoft Graph to the server\'s own mail, administrators are told.',
    ],
    '3.0.52' => [
        'Offer times on a client\'s appointment or reschedule request (Client portal requests, Offer times): up to three times, each checked against the instructor\'s calendar and the authorization. The client is emailed, picks one in their portal and confirms it: the session is booked (or moved), they get the calendar invitation, and the request closes.',
    ],
    '3.0.51' => [
        'Letters: Write a letter on a client\'s page fills in a welcome, appointment, missed-appointment, equipment loan or return, referral acknowledgement or completion letter from the record. Check it, then save it to their documents (and portal), keep it as a note, or download it to print. Administrators change the wording on the Letters page.',
        'The client portal now shows the client\'s practice updates with your feedback (add it under Daily work, Homework support), their finished homework, and a summary of each finished training plan. When you send a progress or final report you can also put a copy in the client\'s portal.',
    ],
    '3.0.50' => [
        'Spreadsheet downloads (Business analytics) gives the everyday lists as CSV files: clients, referrals, tasks, sessions, authorizations, equipment and loans, device follow-ups, incidents, portal requests and contracts. The client list can be filtered by instructor, client type, funding agency and school, and Download these clients gets every match, past the 500 shown.',
        'Each client has a Timeline (a button on their page): every case event newest first under month headings, and the days spent in each status. On a lower-is-better assessment, a falling score now shows as better. The scheduled report email can include the Business summary.',
    ],
    '3.0.49' => [
        'New reports under Business analytics: a Business summary (referrals, new clients, clients served, sessions, no-shows, hours, closures and the rehabilitation rate, compared with the period before and last year, month by month, with the open caseload by instructor), Attendance and no-shows, and Unused authorizations (hours and dollars left on authorizations that ended). Each downloads as CSV.',
        'Data quality lists likely duplicate clients and records to tidy before a report is due. Adding a client who may already have a record now warns first. Administration sets the month your fiscal year starts; reports offer Fiscal year to date and Last fiscal year. The client page shows attendance.',
    ],
    '3.0.48' => [
        'Incoming authorizations (Clients menu): paste an approved authorization email, or forward it to the CMS mailbox, and the system reads the authorization number, client, service, amount and counselor. Check the client, choose Start the track, and the new track form opens filled in for you to check and save. A forwarded email also adds a task. Nothing is sent to AI.',
    ],
    '3.0.47' => [
        'Progress reports can cover only the period since the last report, and can include barriers and recommendations. Choose Final report when training ends: it adds skill levels and scored assessments (first and latest), devices and the closure. AI can draft the barriers and recommendations for you to edit, and the Outcome report, funder report and worksite recommendations each have an AI draft button too. The counselor\'s link now shows the report exactly as it was emailed.',
        'Closing a case schedules follow-up checks at 30, 60 and 90 days. When one is due, a task appears: call the former client and record, under After closure on the client page, whether they are still employed, still using their technology, and whether they need more service (which opens a re-referral task).',
        'Every closure now sends the outcome survey, with one reminder after a week. A client who prefers phone or post is not emailed: ask by phone and enter the answers on the client page. Survey responses has every answer with a CSV. The Outcome report adds results after training and breakdowns by instructor, age band and vision status (new fields on the client edit page).',
    ],
    '3.0.46' => [
        'Completing a session can record the goal worked on and, where a track offers several, the service delivered. A logged entry not yet invoiced can be corrected afterwards (hours and miles, with a reason kept in the audit log) on the track page or in the iPhone app, which now lists a track\'s hours. An entry of 0 hours with miles records travel only.',
        'The Dashboard shows your week: hours logged, hours still booked, and your weekly target.',
    ],
    '3.0.45' => [
        'Each client now has their VR case or participant number, IPE employment goal, IPE date and latest IPE amendment (edit page, and the iPhone app for the number and goal). They print on progress reports and invoices, and the evaluation report\'s justification names the goal.',
        'On the Counselor portal page, Replace with a new counselor moves every client of a counselor who has left to the new one in one step, with a note on each client, and turns off the old counselor\'s portal link.',
    ],
    '3.0.44' => [
        'Amendment requests are followed to their answer: record a request as sent on the amendment page (what you asked for, and the letter, kept on the track), get a follow-up task, then record the reply. An approved change opens the track ready to enter it, and the two are linked. The track and Compliance say when an amendment is awaiting a reply.',
        'Putting a client On Hold now needs a reason (for example, waiting for the authorization) and can have an expected return date; a check-in task appears about every three weeks and on the return date. Setting a client to Active Training without an authorized track gives a reminder.',
    ],
    '3.0.43' => [
        'A session can be moved to a new time from the Schedule page or the iPhone app (Move or cancel more, or Move session on the Actions rotor), instead of cancelling and booking it again. It warns first when the instructor is already booked then or the time is outside the authorization, and the client\'s and instructor\'s calendar entries update in place.',
        'The rest of a weekly series, or a whole group session, can be cancelled in one step; each client gets a calendar cancellation.',
    ],
    '3.0.42' => [
        'Clients see My devices in their portal: what is loaned to them and when it is due back, and any repair under way. They can answer their 30, 60 and 90-day device check-ins there themselves; Device follow-ups marks these as reported by the client.',
        'Clients are emailed a reminder three days before a loaned item is due, and the day after it is overdue (not those who prefer phone or post).',
    ],
    '3.0.41' => [
        'Counselors are emailed when a client misses a session, and when an authorization reaches 80% of its hours or funds. The email gives the date or the authorization number and a link to their portal, never the client\'s name. Their portal now shows each client\'s attendance for the last 90 days, lets them open a report again and confirm they received it.',
        'Clients are emailed a calendar invitation when a session is booked, and a cancellation that removes it from their calendar when it is cancelled (not those who prefer phone or post). Their portal has Add to calendar on each session and a list of past sessions.',
    ],
    '3.0.40' => [
        'Portal links for clients and counselors now stay open while they are used at least every six months. Two weeks before an unused link stops, its holder is emailed and the instructor is alerted, and a client with an expired link can ask for a new one from the expired-link page.',
        'Clients and counselors get a short email when you send them a message (no message text, at most once a day), and clients are emailed when a portal request is answered. Session reminders are not emailed to clients who prefer phone or post; your reminder tells you to call them. The app can send a portal link.',
    ],
    '3.0.39' => [
        'My Account and each person on Users list the phones signed in to the app. Sign one out on its own, or choose Report lost and wipe: the next time that phone connects, the app removes its drafts, unsent entries and saved lists, and signs out. On an iPhone without a passcode the app no longer keeps anything between uses.',
        'The privacy notice is now in Spanish too (choose Español at the top), and says what changed this week: releases of information, copies of records from the portal, locked case notes and the lost-phone wipe.',
    ],
    '3.0.38' => [
        'A privacy incident log (Administration, Privacy incidents, or from Incident reports): report a misdirected report, a lost device or access by the wrong person; record the risk assessment, the people affected, each notice sent and follow-up, with the 60-day notice deadline and a reminder task two weeks before it.',
        'Clients can ask in their portal for a copy of their records or a correction. Each request is due in 30 days, staff can publish an accessible copy of the record to the client\'s portal, and the request closes with an outcome the client sees.',
    ],
    '3.0.37' => [
        'The audit log now shows who opened each client\'s file (on the website, in the app and through the portals) and every bulk export. A client record can be put on hold, so it is not archived, purged or emptied from the trash, and only an administrator can delete an authorization, IPE or release document.',
        'Guardian name, phone and email can be edited on the client and in the app, with a call link. Compliance lists minors with no guardian consent and clients with no privacy notice recorded, and a task reminds you when a client with a guardian turns 18.',
    ],
    '3.0.36' => [
        'Case notes lock 30 days after they are written. A later correction is added as an addendum beside the original, and every earlier version of an edited note is kept and shown under the note.',
        'Adult clients can sign their own release of information, by email or on paper, naming who receives what and why. It is valid for one year. The client page, the Compliance page and the report screens show when no current release covers a recipient. Email subjects no longer carry client names, and Administration has a Vendor agreements page.',
    ],
    '3.0.35' => [
        'A referral that will not become a client is closed with a reason, and the person who sent it is emailed the outcome. A referral for someone already on file is attached to their record (a closed record is reopened), so no second record is made.',
        'Closing a case asks why it closed and, if you know it, the employment or independence outcome, and lists anything still open on the record. A due progress report now opens a task for you to add a short narrative and send it.',
    ],
    '3.0.34' => [
        'Invoices take part payments with the date the money came in, write-offs with a reason, and can be closed as Denied or Void: their hours go back to unbilled so you can fix them and invoice again. Your vendor number, remit-to address and due date print on every invoice.',
        'Hours, mileage and expenses outside an authorization (its dates, its hours or its dollars) are refused until the authorization is amended on the track, with a message saying how far over it would go.',
        'A track can be VR or agency, private pay (invoiced to the client) or no charge (hours logged at $0, never invoiced).',
    ],
    '3.0.33' => [
        'Administrators: System health (open it from Administration) shows on one page whether every scheduled job, the backups, email and storage are working, with anything that needs attention listed first.',
    ],
    '3.0.32' => [
        'On the iPhone, completing a session asks for the hours (the scheduled length unless you change it), miles and the session note before the client signs. Group sessions on the website take one Hours field for everyone who attended.',
        'Forms that create something (incidents, device requests, homework, message replies, equipment, new clients and others) save once even if Enter is pressed twice. A guardian consent request is not sent if another one was sent since you opened the page.',
    ],
    '3.0.31' => [
        'One form for a session: on a training track, Record a session saves the hours, the session note, or both, and the note can be free text, BIRP, PAIP or SOAP, with Generate structured note. On the schedule, Mark completed lets you change the hours, add miles and write the note in the same row.',
        'Microsoft sign-in links your account by its email the first time, with no extra step. A client email from a referral form gets reminders and portal links straight away.',
    ],
    '3.0.30' => [
        'Quieter combo boxes: Area choices on the goal-template pickers are plain names; the track page waits until you settle on an area before searching; matching templates are grouped by area so each option is the goal alone.',
    ],
    '3.0.29' => [
        'The Service bundle choice on a training track is quieter: plain bundle names as you arrow through, with the chosen bundle\'s categories listed after the field.',
        'The privacy notice now has a "Your rights under HIPAA" section.',
    ],
    '3.0.28' => [
        'Clients see “Your progress” in their portal: goals met, hours used, the next session and homework still to do, in plain sentences.',
        'A “New in this version” notice on the Dashboard and a “What\'s new” section in Help list what changed, in caseworker terms.',
        'Capacity planning shows, per instructor and period, hours authorized, logged, remaining and still scheduled against their weekly hours, and says who is over capacity.',
        'Scheduled report emails: the Administration page can send the monthly outcome and funder summaries to chosen addresses on a chosen day; a re-run never sends twice.',
        'System health: health.php reports database, last backup and job heartbeats for an outside monitor, and administrators get an email if the nightly backup or watchdog stops.',
        'iPhone: Siri and the Shortcuts app can open Log hours, Add a note, the voice assistant, and read today\'s session count; a home-screen widget shows today\'s sessions with no client names; a Check in action on today\'s sessions records your arrival, and works offline.',
        'Installer: optional support phone and privacy-notice details; an end-to-end installer test; a script that builds a staging copy with client data scrubbed and email switched off.',
        'Client portal: a "Your progress" summary near the top tells each client, for every active training plan, how many goals are met, hours used of hours authorized, their next session and how much homework is still to do (in Spanish for Spanish-speaking clients).',
        'This What\'s new list: in the user guide, and as a short notice on the Dashboard the first time you sign in after an update. Choose Got it to hide the notice.',
    ],
    '3.0.27' => [
        'The Dashboard starts with Today: overdue and due-today tasks, today\'s sessions, unread messages, device follow-ups due and new portal requests, each a link to where it is done.',
        'Log a session can save the session note in the same step, and Mark completed on the schedule takes an optional note.',
        'Clients can prefer Spanish: their portal link, consent, survey and reminder emails, and the portal itself, open in Spanish. The referral form asks the language.',
        'Client records remembers your caseload filter and starts on My clients when your access is caseload-scoped.',
        'A new Administration page (People & permissions, Sign-in & security, Forms & email, Data, AI) takes the admin sections out of My Account. A support phone number set there appears on client pages.',
        'Invoices: filter by agency, month or text; mark every shown draft submitted at once; optional billing cut-off date.',
        'One remembered report-period picker on the outcomes, funder, agency, RSA-911, utilization, capacity and risk reports.',
        'Draft homework from a session note with AI (nothing is assigned until you review it). Lesson plans list objectives, numbered steps and how the learner knows it is done.',
        'Ask the knowledge base explains when nothing matched and can offer a marked general-knowledge answer.',
        'iPhone: optional local reminders (no client names), and a read-only offline copy of your client list, schedule and follow-ups.',
    ],
    '3.0.26' => [
        'A quick key on every main menu link; the full list is under "Which keyboard and JAWS shortcuts work here?" in the user guide.',
        'Low-vision controls say what changed ("Dark. Display updated."), and a menu hint closes with Escape however it was opened.',
        'Sign-in and security tightened: password-reset requests are limited per account, the billing permission no longer opens every assistive technology module, and completing or reopening a task is recorded in the audit log.',
        'Daily work & review now says, after a session ends, to mark it completed on the schedule (which logs the hours) and then write the session note.',
        'Many small screen-reader fixes on staff and client pages: unique link names for same-named clients, field-level error messages on more forms, required markers on the consent signature and portal practice fields.',
    ],
    '3.0.25' => [
        'Quick keys from any page: 1 Dashboard, 2 Task list, 3 Daily work & review, 4 Client records, 5 Session schedule, 6 Messages, 7 Equipment & loans, 8 Invoices, 9 Notifications, 0 Go to main menu, M Skip to main content, S Site search, U User guide, A My Account. Hold the browser\'s access-key modifier (Alt in Chrome and Edge on Windows).',
        'N opens the page\'s add form (Add a task, Schedule a session, Add a note and others); T moves to Log a session on a training track.',
        'JAWS reads each shortcut with its link or button, never as a separate line.',
    ],
    '3.0.24' => [
        'Menu and shortcut hints are read together with the link, so they no longer cost an extra keystroke in JAWS.',
    ],
    '3.0.23' => [
        'Final code audit of the recent work: no high-severity findings. Breadcrumbs and the Go back, Dashboard and Go to main menu shortcuts appear only on staff pages, not on client pages.',
        '"Low-vision controls" is a heading again, with a Show display options button under it; the "Go to main menu" link no longer sounds like the Main navigation landmark.',
        'Voice assistant: after an unclear answer to a confirmation, only a plain yes or no decides it; anything else cancels the change.',
        'The privacy notice names the operator, address, the governing law and the hosting provider.',
        'Includes everything from 3.0.22, which was not deployed on its own.',
    ],
    '3.0.22' => [
        'The main menu is grouped under headings (Today, Clients, Services, Equipment, Billing, compliance & reports, Help & account), and every link has a one-sentence hint.',
        'Breadcrumbs on the client, client edit, track and track edit pages.',
        'Collapsed forms (Add a task, Schedule a session, Add a note, Add equipment) have a heading, and open themselves when there is an error to fix or a link points to them.',
        'Training track: "On this page" links, Log a session moved up after the totals, and "No authorization entered" instead of 0 hours and 0%.',
        'Lists come before add forms on Tasks, Schedule and client Notes; Daily work & review is grouped by Overdue, Due today, This week, Later and No date.',
        'Administration: templates split into four libraries, equipment search and status filters, lists first on Incidents, Contracts and Device purchases, and audit log filters by user, action and date.',
        'Client pages: the referral confirmation shows the referral number and the date to expect contact; clearer expired-link messages; "Your training plan" headings on the portal.',
        'Rewritten user guide (every topic starts with a question), and the privacy notice page.',
        'iPhone: log hours from a client or a track; each list row is one VoiceOver stop with its buttons in the Actions rotor; account settings on the phone.',
    ],
];
