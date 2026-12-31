<?php
require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/ai.php';
// Open to everyone: clients, guardians, referrers, counselors and staff (the iPhone
// app and its sign-in screen link here). Statements that depend on how this site is
// configured (AI provider, redaction, record retention) are read from its settings,
// so the notice stays true when an administrator changes them.
$viewer = optional_login();
// In English and Spanish (3.0.39): the Spanish text is inc/privacy_es.php, with the same facts.
// A signed-in staff member gets it in English with their English menu, as on help.php (4.28.0):
// the shared session language a client's portal set must not switch the staff page to Spanish.
if (!$viewer) enable_public_translation();
$org = brand('org');
$contact = (string)(cfg('support_email') ?: cfg('mail_from'));
$mail = $contact !== '' ? '<a href="mailto:' . h($contact) . '">' . h($contact) . '</a>' : 'us';
$aiOn = ai_enabled();
$aiProvider = $aiOn ? (ai_providers()[ai_cfg()['provider']]['label'] ?? 'an AI service') : '';
$redact = ai_redaction_on();
// Session recording in the iPhone app (4.40.0) and the Mac app, calls too (4.42.0): described when an administrator has turned it on.
$recordingOn = recording_enabled();
$retYears = (int)(setting('retention_years') ?? '0');
// Who runs the service, the law it follows and its host: Administration, Settings, Privacy
// notice (4.3.0; also $CONFIG['brand'] in config.php). The HIPAA rights section shows only when
// Settings says HIPAA applies, and Public wording can add a section of the business's own.
$operator = brand('privacy_operator');
$address = brand('privacy_address');
$law = brand('privacy_law');
$hosting = brand('privacy_hosting');
$hipaa = brand('hipaa') === 'yes';
$extraHeading = trim((string)(page_lang() === 'es' && wording_stored('privacy_extra_heading', 'es') !== '' ? wording_stored('privacy_extra_heading', 'es') : wording_stored('privacy_extra_heading', 'en')));
$extraHtml = $extraHeading === '' ? '' : '<section aria-labelledby="extra"><h2 id="extra">' . wording_html('privacy_extra_heading') . '</h2>'
    . implode('', array_map(fn($para) => '<p>' . $para . '</p>', wording_paragraphs_html('privacy_extra_body'))) . "</section>\n";
const PRIVACY_UPDATED = '2026-10-16';
page_header('Privacy notice', $viewer);
if (!$viewer) echo lang_toggle();
if (page_lang() === 'es') {
    require __DIR__ . '/inc/privacy_es.php';
    page_footer();
    exit;
}
?>
<h1>Privacy notice</h1>
<p>This notice explains what information <?= h($org) ?> keeps about you, why, who it is shared with, and the choices you have. It covers this website (including the referral form, the client portal and the counselor portal) and the staff iPhone, Mac and Android apps.</p>
<p>Last updated <?= h(fmt_date(PRIVACY_UPDATED)) ?>.</p>
<?php if ($operator !== '' || $address !== '' || $law !== ''): ?>
<p><?php if ($operator !== '' || $address !== ''): ?><?= h($org) ?><?= $operator !== '' ? ' is run by ' . h($operator) : '' ?><?= $address !== '' ? ', ' . h($address) : '' ?>.<?php endif; ?><?php if ($law !== ''): ?> We follow <?= h($law) ?>.<?php endif; ?></p>
<?php endif; ?>

<nav aria-labelledby="privacy-toc-h"><h2 id="privacy-toc-h">On this page</h2>
<ul>
  <li><a href="#collect">What we collect</a></li>
  <li><a href="#use">How we use it</a></li>
  <li><a href="#share">Who we share it with</a></li>
  <li><a href="#ai">AI and voice features</a></li>
  <li><a href="#cookies">Cookies and your browser</a></li>
  <li><a href="#security">How we protect it</a></li>
  <li><a href="#keep">How long we keep it</a></li>
  <li><a href="#choices">Your choices</a></li>
<?php if ($hipaa): ?>  <li><a href="#hipaa">Your rights under HIPAA</a></li><?php endif; ?>
  <li><a href="#iphone">The staff iPhone, Mac and Android apps</a></li>
<?php if ($extraHeading !== ''): ?>  <li><a href="#extra"><?= wording_html('privacy_extra_heading') ?></a></li>
<?php endif; ?>  <li><a href="#contact">Questions and requests</a></li>
</ul></nav>

<section aria-labelledby="collect"><h2 id="collect">What we collect</h2>
<h3>About clients and students</h3>
<ul>
  <li>Contact details: name, date of birth, phone, email and address.</li>
  <li>Information that helps us serve you: your disability and access needs, the technology you use, your preferred formats and language.</li>
  <li>School details and a parent or guardian's contact details, for students.</li>
  <li>Your vocational rehabilitation (VR) counselor, funding authorizations and billing records.</li>
  <li>Records of our services: case notes, assessments, goals, training hours, equipment loans, incident reports and documents you or we upload, including signatures.</li>
  <li>What you send us through the client portal: messages, requests, practice logs, documents and changes to your contact details.</li>
  <li>Consent forms a guardian signs and releases of information you sign (typed name, date and the internet address it was signed from), and survey answers you choose to give.</li>
  <li>Emails you send to our office address may be filed in your record.</li>
</ul>
<h3>About people who refer someone</h3>
<p>Your name, email, phone and organization, how you know the person, and what they need help with. For self-referrals, a monthly income range, which only decides whether training is free. We record the internet address a referral was sent from, to stop misuse.</p>
<h3>About VR counselors</h3>
<p>Your name, email and agency, the clients linked to you, and messages you send through the counselor portal.</p>
<h3>About staff</h3>
<p>Your name, email, sign-in security settings, working hours, and a record of what you do in the system (the audit log), including the internet address you sign in from.</p>
<p>We do not collect your location.</p>
</section>

<section aria-labelledby="use"><h2 id="use">How we use it</h2>
<ul>
  <li>To provide assistive technology assessment, training and equipment services.</li>
  <li>To schedule sessions, send reminders and keep in touch with you.</li>
  <li>To report progress to your VR counselor or funding agency and to bill for services they authorize.</li>
  <li>To meet our legal, contract and record-keeping duties, and to keep the system secure.</li>
</ul>
<p>We do not sell your information, and we do not use it for advertising.</p>
</section>

<section aria-labelledby="share"><h2 id="share">Who we share it with</h2>
<ul>
  <li><strong>Your VR counselor or funding agency</strong>, when they referred you or pay for your services: progress reports, evaluation reports, authorization requests and invoices.</li>
  <li><strong>Microsoft 365</strong>, which sends and receives our email (including sign-in codes and reminders), holds our encrypted off-site backup copies, and lets staff sign in with a Microsoft account.</li>
  <?php if ($aiOn): ?>
  <li><strong><?= h($aiProvider) ?></strong>, the AI service we use for drafting help. See <a href="#ai">AI and voice features</a>.</li>
  <?php endif; ?>
  <?php if ($hosting !== ''): ?>
  <li><strong><?= h($hosting) ?></strong>, which provides the server this system runs on. We set up and manage the server ourselves; <?= h($hosting) ?> provides the computer and its connection, not access to our records.</li>
  <?php else: ?>
  <li><strong>The company that hosts our server</strong>, which stores the system for us.</li>
  <?php endif; ?>
  <li>Anyone else, such as an employer or a doctor, only when you sign a release naming them (it lasts one year and you can withdraw it), or when the law requires it.</li>
</ul>
</section>

<section aria-labelledby="ai"><h2 id="ai">AI and voice features</h2>
<?php if ($aiOn): ?>
<p>Staff can use AI to help draft notes, reports, translations and plans. A staff member always reviews AI suggestions before they are saved. Requests go to <?= h($aiProvider) ?>.</p>
<?php if ($redact): ?>
<p>Before a request is sent, the system removes names, email addresses, phone numbers, street addresses and dates of birth. The description of needs and services is still sent, because the draft depends on it. Two kinds of request are not fully de-identified: translations, and spoken requests to the voice assistant.</p>
<?php else: ?>
<p>Requests may include identifying details such as names, because removal of identifiers is currently turned off.</p>
<?php endif; ?>
<p>We record which AI feature was used and how long the request was, not its contents.</p>
<?php else: ?>
<p>AI drafting features are currently turned off. If we turn them on, this notice will be updated first.</p>
<?php endif; ?>
<p>On the website, the voice assistant uses your web browser's speech recognition. Some browsers, such as Google Chrome, send the audio to the browser maker to turn it into text. On the iPhone app, speech is turned into text on the phone when the phone supports it, otherwise by Apple. We do not store voice recordings.</p>
</section>

<section aria-labelledby="cookies"><h2 id="cookies">Cookies and your browser</h2>
<p>We use one cookie, which keeps you signed in and is deleted when you close your browser. Display choices you make, such as text size and colors, are saved in your own browser.<?= $recordingOn && function_exists('speech_ready') && speech_ready() ? ' A session a staff member records on the website is kept, encrypted, in that staff member\'s own browser for at most ' . RECORDING_KEEP_DAYS . ' days. It is deleted sooner when a staff member chooses to sign out there.' : '' ?> We do not use analytics, tracking or advertising cookies, and the site loads nothing from other companies.</p>
</section>

<section aria-labelledby="security"><h2 id="security">How we protect it</h2>
<ul>
  <li>Every connection to this site is encrypted (HTTPS).</li>
  <li>Staff sign in with two-step verification or a passkey, and are signed out after a period of inactivity.</li>
  <li>Each staff member sees only the areas, and where set up only the clients, their role needs.</li>
  <li>Changes, and who opened each client's record, are recorded in an audit log.</li>
  <li>Case notes cannot be changed 30 days after they are written. A correction is added beside the note, and earlier versions are kept.</li>
  <li>Uploaded files are kept outside the public part of the website. Off-site backup copies are encrypted.</li>
</ul>
</section>

<section aria-labelledby="keep"><h2 id="keep">How long we keep it</h2>
<ul>
  <li>Service records are kept for as long as our funders, contracts and the law require.<?php if ($retYears > 0): ?> Records of closed clients are archived automatically after <?= $retYears ?> year<?= $retYears === 1 ? '' : 's' ?>.<?php endif; ?></li>
  <li>Items staff delete go to a trash folder and are permanently removed after 30 days, except authorizations, plans and releases, and records kept on hold.</li>
  <li>Daily backups are kept for 30 days.</li>
  <li>Sign-in records and the audit log are kept to protect the system.</li>
</ul>
</section>

<section aria-labelledby="choices"><h2 id="choices">Your choices</h2>
<ul>
  <li><strong>See your information.</strong> Ask for a copy of your record in your client portal, or ask us. We answer within 30 days.</li>
  <li><strong>Correct it.</strong> Update your contact details in your client portal, or ask there or ask us to correct anything else.</li>
  <li><strong>Withdraw consent.</strong> You, or a parent or guardian, can withdraw a consent or a release at any time by contacting us. This does not undo what was shared before.</li>
  <li><strong>Surveys are optional.</strong> You can skip any question.</li>
</ul>
</section>

<?php if ($hipaa): ?>
<section aria-labelledby="hipaa"><h2 id="hipaa">Your rights under HIPAA</h2>
<p>We treat your service and health-related records as protected health information under HIPAA, the federal health privacy law (the Health Insurance Portability and Accountability Act). You have the right to:</p>
<ul>
  <li><strong>Get a copy of your records.</strong> Ask us in writing; we will provide a copy, usually within 30 days, in the format you ask for where we can.</li>
  <li><strong>Ask us to correct your records.</strong> If we disagree, we will tell you why in writing and you can add a statement of your own.</li>
  <li><strong>Know who we have shared your records with</strong>, other than for your treatment, payment and running our services.</li>
  <li><strong>Ask us to limit</strong> what we share, and to contact you in a particular way or at a particular place. We will say yes to every reasonable request.</li>
  <li><strong>Get a paper copy of this notice</strong> at any time, even if you agreed to receive it electronically.</li>
  <li><strong>Choose someone to act for you</strong>, such as a legal guardian or someone with medical power of attorney.</li>
</ul>
<p>We never sell your information, and we will ask for your written permission before using it for marketing or for any purpose not described in this notice. You can withdraw that permission at any time. If a breach of your information ever happens, we will tell you.</p>
<p>If you believe your privacy rights have been violated, you can complain to us (see <a href="#contact">Questions and requests</a>) or to the U.S. Department of Health and Human Services, Office for Civil Rights, at <a href="https://www.hhs.gov/ocr/complaints/">hhs.gov/ocr/complaints</a> or 1-800-368-1019. We will not retaliate against you for complaining.</p>
</section>
<?php endif; ?>

<section aria-labelledby="iphone"><h2 id="iphone">The staff iPhone, Mac and Android apps</h2>
<p>The iPhone app is for <?= h($org) ?> staff. It connects only to this website over an encrypted connection.</p>
<ul>
  <li>Your sign-in is kept in the iPhone's Keychain. Unsent notes, hours and drafts are kept in protected app storage and are not included in iPhone backups. Drafts are removed after 14 days or when you sign out. Unsent entries are kept until they are sent, for up to 30 days, and are removed when the phone is wiped or the server is changed. On an iPhone without a passcode the app keeps none of them.</li>
  <li>If a phone is lost, staff can report it lost from the website: the next time it connects, the app removes everything it keeps and signs out.</li>
  <li>On the iPhone, the app asks to use Face ID (to lock the app), the camera (to scan documents), the microphone and speech recognition (for the voice assistant<?= $recordingOn ? ' and session recording' : '' ?>), and Photos (only to save a document image you choose).</li>
  <li>On an Android phone or tablet, the app asks to use the camera (only when you choose to take a photo of a document or to scan an equipment label; a label is read on the device, and no picture of it is kept or sent), the microphone (for the voice assistant<?= $recordingOn ? ' and session recording' : '' ?>), and notifications (for reminders<?= $recordingOn ? ' and to show that a recording is being made' : '' ?>).</li>
  <?php if ($recordingOn): ?>
  <li>Staff can record a session in the iPhone or Mac app, only after confirming each time that everyone on the session agreed to be recorded. The recording is made and kept only on the staff member's phone or Mac, for <?= RECORDING_KEEP_DAYS ?> days, and then deleted; it is never uploaded and is not included in iPhone backups. The phone or Mac turns the speech into text itself. Only that text goes to <?= $aiOn ? h($aiProvider) : 'the AI service' ?>, and only when the staff member chooses Generate to draft the case note, which they review and edit before saving. The note says it was drafted from a recording.</li>
  <li>On a Mac, staff can also record a call, for example in Zoom, FaceTime, Microsoft Teams or Remote Incident Manager. They first confirm that everyone on the call agreed to be recorded. The recording holds their microphone and the sound of the call app they choose. If they choose All sound on this Mac, it holds all sound on the Mac except the app itself, VoiceOver and the system's speech. Choosing a web browser can also take sound from other apps that show web pages, such as Mail or Messages. The audio stays on the Mac for <?= RECORDING_KEEP_DAYS ?> days; only the text goes to <?= $aiOn ? h($aiProvider) : 'the AI service' ?>, as above. The note names the app the call's sound came from.</li>
  <?php endif; ?>
  <?php if ($recordingOn && function_exists('speech_ready') && speech_ready()): ?>
  <li>Staff can also record a session or a call on this website, in Google Chrome or Microsoft Edge on their work computer, after confirming each time that everyone agreed to be recorded. The recording is made and kept only in that web browser, encrypted, for at most <?= RECORDING_KEEP_DAYS ?> days, and then deleted. It is deleted sooner when a staff member chooses to sign out in that browser. It is never sent to this website or to anyone else. The browser turns the speech into text itself, with speech software this website supplies. Only that text goes to <?= $aiOn ? h($aiProvider) : 'the AI service' ?>, to draft the case note, which the staff member reviews and edits before saving. For a call, the browser records the sound the staff member chooses to share and their microphone, never the picture. The note says it was drafted from a recording made on the website.</li>
  <?php endif; ?>
  <li>The same app runs on a Mac, for staff. There your sign-in is kept in the Mac's keychain, and unsent notes, hours and drafts in the app's own sandboxed storage, which is left out of backups and protected by FileVault when it is on. Drafts are removed after 14 days or when you sign out. Unsent entries are kept until they are sent, for up to 30 days, and are removed when the Mac is wiped or the server is changed. The app can lock with Touch ID or the Mac's password, and a lost Mac can be reported lost in the same way as a phone. On the Mac, the app asks to use the microphone, speech recognition and System Audio Recording. System Audio Recording takes only the sound of the call app the staff member chooses. If they choose All sound on this Mac, it takes all sound on the Mac except the app itself, VoiceOver and the system's speech. The app uses these only to record sessions<?= $recordingOn ? '' : ', which is turned off' ?>.</li>
  <li>The apps contain no analytics, advertising or tracking, and do not collect your location.</li>
</ul>
</section>

<?= $extraHtml ?><section aria-labelledby="contact"><h2 id="contact">Questions and requests</h2>
<p>To ask a question, request a copy or correction of your information, or make a complaint, email <?= $mail ?><?= $operator !== '' ? ', or write to ' . h($operator) . ($address !== '' ? ' at ' . h($address) : '') : '' ?>.<?= $operator !== '' ? ' ' . h($operator) . ' handles privacy requests.' : '' ?> We will answer as soon as we can. If we change this notice, we will update the date at the top.</p>
</section>
<p lang="en"><a href="accessibility.php">Accessibility statement</a></p>
<?php page_footer();
