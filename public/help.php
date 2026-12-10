<?php
require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/layout.php';
// Open to everyone: clients, guardians and referrers reach it from the footer of
// the public pages (which may be in Spanish), so the shared sections are
// translated. The copy is used only on this page, so its Spanish lives here.
// Signed-in staff see it in English with their full navigation: the staff
// header is English only, and would otherwise be read inside lang="es".
$viewer = optional_login();
if (!$viewer) enable_public_translation();
register_translations([
    'Help and glossary' => 'Ayuda y glosario',
    'Use this guide to find your way around, fill in forms, and understand common terms.' => 'Use esta guía para orientarse, llenar formularios y entender términos comunes.',
    'Help topics' => 'Temas de ayuda',
    'Your client portal' => 'Su portal de cliente',
    'Signing a consent form' => 'Firmar un formulario de consentimiento',
    'The referral form' => 'El formulario de referencia',
    'The survey' => 'La encuesta',
    'Filling in forms' => 'Cómo llenar formularios',
    'Reading and navigation' => 'Lectura y navegación',
    'Privacy notice (separate page)' => 'Aviso de privacidad (página aparte)',
    'Getting help' => 'Cómo obtener ayuda',
    'Common terms' => 'Términos comunes',
    'Your portal is a private page reached through the link we emailed you. Keep the link to yourself: anyone who has it can see your page. There is no password.'
        => 'Su portal es una página privada a la que se llega con el enlace que le enviamos por correo electrónico. No comparta el enlace: cualquier persona que lo tenga puede ver su página. No hay contraseña.',
    'The link works for 180 days. Only the newest link works: when we send you a new one, any older link stops working. If your link stops working, contact us for a new one.'
        => 'El enlace funciona durante 180 días. Solo funciona el enlace más reciente: cuando le enviamos uno nuevo, cualquier enlace anterior deja de funcionar. Si su enlace deja de funcionar, comuníquese con nosotros para recibir uno nuevo.',
    'On the portal you can see your upcoming sessions and your progress, mark practice and homework as done with the button “I\'ve done this”, log practice you did on your own, ask for an appointment or other help, share a document with your instructor, send your instructor a message, and update your contact information.'
        => 'En el portal puede ver sus próximas sesiones y su progreso, marcar la práctica y la tarea como hechas con el botón “Ya lo hice”, registrar la práctica que hizo por su cuenta, pedir una cita u otra ayuda, compartir un documento con su instructor, enviar un mensaje a su instructor y actualizar su información de contacto.',
    'On the portal you can:' => 'En el portal puede:',
    'See your upcoming sessions and your progress.' => 'Ver sus próximas sesiones y su progreso.',
    'Mark practice and homework as done with the button “I\'ve done this”.' => 'Marcar la práctica y la tarea como hechas con el botón “Ya lo hice”.',
    'Log practice you did on your own.' => 'Registrar la práctica que hizo por su cuenta.',
    'Take practice quizzes your instructor gives you. There is no time limit, and you can take a quiz as many times as you like.' => 'Responder los cuestionarios de práctica que le asigne su instructor. No hay límite de tiempo y puede responder un cuestionario las veces que quiera.',
    'Ask for an appointment or other help.' => 'Pedir una cita u otra ayuda.',
    'Share a document with your instructor.' => 'Compartir un documento con su instructor.',
    'Send your instructor a message.' => 'Enviar un mensaje a su instructor.',
    'Update your contact information.' => 'Actualizar su información de contacto.',
    'Signing a release form' => 'Firmar un formulario de autorización',
    'A release form asks your permission to share some of your information with a person or agency you know, such as your counselor. The page names who receives it, what is shared and why. You do not have to sign it.'
        => 'Un formulario de autorización le pide permiso para compartir parte de su información con una persona o agencia que usted conoce, como su consejero. La página dice quién la recibe, qué se comparte y por qué. No tiene que firmarlo.',
    'To sign, type your full name as the page shows it, then choose “Sign and submit”. Typing your name is your electronic signature. You can withdraw a release later by contacting us. A release link stops working {days} days after it is sent; ask us for a new one if yours has expired.'
        => 'Para firmar, escriba su nombre completo como lo muestra la página y luego elija “Firmar y enviar”. Escribir su nombre es su firma electrónica. Puede retirar una autorización más adelante comunicándose con nosotros. Un enlace de autorización deja de funcionar {days} días después de enviarse; pídanos uno nuevo si el suyo venció.',
    'Signing a document' => 'Firmar un documento',
    'We may email you a document to read and sign, such as a consent to services or an equipment loan agreement. Read the whole document on the page. If you have questions, reply to the email before you sign.'
        => 'Es posible que le enviemos por correo electrónico un documento para leer y firmar, como un consentimiento para servicios o un acuerdo de préstamo de equipo. Lea todo el documento en la página. Si tiene preguntas, responda al correo antes de firmar.',
    'To sign, type your full name as the page shows it, then choose “Sign and submit”. The page then confirms that it was signed, and you can print or save it. A signing link stops working {days} days after it is sent; ask us for a new one if yours has expired.'
        => 'Para firmar, escriba su nombre completo como lo muestra la página y luego elija “Firmar y enviar”. La página confirma entonces que quedó firmado, y usted puede imprimirla o guardarla. Un enlace para firmar deja de funcionar {days} días después de enviarse; pídanos uno nuevo si el suyo venció.',
    'Each form on the portal is sent on its own. After you send one, a message at the top of the page says whether it went through. If the page was open for a long time, it may ask you to send the form again; what you typed is kept.'
        => 'Cada formulario del portal se envía por separado. Después de enviar uno, un mensaje en la parte superior de la página indica si se envió. Si la página estuvo abierta mucho tiempo, es posible que le pida enviar el formulario de nuevo; lo que escribió se conserva.',
    'A consent form lets a parent or guardian agree to services for a student. Read the agreement on the page. To sign, type the guardian\'s full name exactly as it is shown above the signature box, then choose “Sign and submit”. Typing the name is your electronic signature; nothing needs to be drawn or printed.'
        => 'Un formulario de consentimiento permite que un padre, madre o tutor acepte los servicios para un estudiante. Lea el acuerdo en la página. Para firmar, escriba el nombre completo del tutor exactamente como aparece encima del cuadro de firma y luego elija “Firmar y enviar”. Escribir el nombre es su firma electrónica; no hace falta dibujar ni imprimir nada.',
    'After you sign, the page confirms it and a record is placed in the student\'s file. You can withdraw consent at any time by contacting us. A consent link stops working {days} days after it is sent; ask us for a new one if yours has expired.'
        => 'Después de firmar, la página lo confirma y se guarda un registro en el expediente del estudiante. Puede retirar su consentimiento en cualquier momento comunicándose con nosotros. Un enlace de consentimiento deja de funcionar {days} días después de enviarse; pídanos uno nuevo si el suyo venció.',
    'Anyone can use the referral form to request assistive technology services: a school, a medical provider, an agency, an employer, a family member, or the person themselves. Required fields are marked with an asterisk (*). If something is missing, a list of the problems appears at the top of the form, with a link to each field.'
        => 'Cualquier persona puede usar el formulario de referencia para solicitar servicios de tecnología de asistencia: una escuela, un proveedor médico, una agencia, un empleador, un familiar o la propia persona. Los campos obligatorios están marcados con un asterisco (*). Si falta algo, aparece una lista de los problemas al principio del formulario, con un enlace a cada campo.',
    'After you send it, the page confirms that it was received. It shows your referral number and the date we will contact you by. Write down the number. If you have not heard from us by that date, email us and mention your referral number.'
        => 'Después de enviarlo, la página confirma que se recibió. Muestra su número de referencia y la fecha en que nos comunicaremos con usted a más tardar. Anote el número. Si no tiene noticias nuestras para esa fecha, escríbanos por correo electrónico e indique su número de referencia.',
    'After training, we may email you a short survey with three questions: how satisfied you are, how well the training met your goals, and any comments. The first two are required; comments are optional. You can answer it once, and your answers go to our team to improve our services.'
        => 'Después de la capacitación, es posible que le enviemos por correo electrónico una breve encuesta de tres preguntas: qué tan satisfecho está, qué tan bien la capacitación cumplió sus metas y cualquier comentario. Las dos primeras son obligatorias; los comentarios son opcionales. Puede responderla una vez, y sus respuestas llegan a nuestro equipo para mejorar nuestros servicios.',
    'Fields marked with an asterisk (*) or with the word (required) are required. Read the label and any instructions beside a field before entering information. Review the entries before choosing Save, Send, or Submit. Changing a list selection does not save it: use the button beside the list.'
        => 'Los campos marcados con un asterisco (*) o con la palabra (obligatorio) son obligatorios. Lea la etiqueta y las instrucciones junto a cada campo antes de escribir. Revise lo que escribió antes de elegir Guardar o Enviar. Cambiar una opción de una lista no la guarda: use el botón que está junto a la lista.',
    'If an error appears, read the message, correct the named field, and try again. A file field lets you choose a file from your device. After signing in again or reloading, you may need to choose the file again.'
        => 'Si aparece un error, lea el mensaje, corrija el campo indicado e inténtelo de nuevo. Un campo de archivo le permite elegir un archivo de su dispositivo. Después de volver a iniciar sesión o de recargar la página, es posible que tenga que elegir el archivo otra vez.',
    'For dates, use the format shown by your browser or its date picker. Search filters narrow the list; clear the filters to see more results. If you are unsure what a form is asking, contact the office using the email link at the bottom of the page before submitting.'
        => 'Para las fechas, use el formato que muestra su navegador o su selector de fechas. Los filtros de búsqueda acotan la lista; quite los filtros para ver más resultados. Si no está seguro de lo que pide un formulario, comuníquese con la oficina mediante el enlace de correo electrónico al final de la página antes de enviarlo.',
    'Near the top of each page is the heading “Low-vision controls”. Choose the button “Show display options” under it to choose colors and contrast. Open “Text size and reading options” for text up to 200%, extra spacing, a narrower reading width, highlighted links, and reduced motion. “Reset display” restores the defaults. Preferences are saved in this browser when storage is available. You can also use your browser’s zoom or your device’s high-contrast settings.'
        => 'Cerca de la parte superior de cada página está el encabezado “Controles para baja visión”. Elija el botón “Mostrar opciones de visualización” que está debajo para elegir colores y contraste. Abra “Tamaño del texto y opciones de lectura” para agrandar el texto hasta un 200 %, añadir espacio, estrechar el ancho de lectura, resaltar los enlaces y reducir el movimiento. “Restablecer la vista” vuelve a los valores predeterminados. Las preferencias se guardan en este navegador cuando es posible. También puede usar el zoom de su navegador o la configuración de alto contraste de su dispositivo.',
    'Press Tab to move forward through links and controls, and Shift+Tab to move back. The “Skip to main content” link moves past the repeated navigation. Scrollable tables can receive keyboard focus so you can use arrow keys to read columns that are off screen.'
        => 'Presione Tab para avanzar por los enlaces y controles, y Mayús+Tab para retroceder. El enlace “Saltar al contenido principal” pasa por alto la navegación repetida. Las tablas desplazables pueden recibir el foco del teclado para que use las flechas y lea las columnas que no se ven en la pantalla.',
    'If you have a question, or something on this website does not work, email us. The address is at the bottom of every page, after “Questions? Email”. If you use the client portal, you can also send your instructor a message there.'
        => 'Si tiene una pregunta, o algo de este sitio web no funciona, escríbanos por correo electrónico. La dirección está al final de cada página, después de “¿Preguntas? Escriba a”. Si usa el portal de cliente, también puede enviar un mensaje a su instructor desde allí.',
    'Tell us the name of the page and what went wrong. If you sent a referral, include your referral number. Please do not email private details, such as medical information or your portal link.'
        => 'Indíquenos el nombre de la página y qué salió mal. Si envió una referencia, incluya su número de referencia. Por favor, no envíe por correo electrónico datos privados, como información médica o el enlace de su portal.',
    'Our privacy notice explains what information we keep, why, who we share it with, and your choices.'
        => 'Nuestro aviso de privacidad explica qué información guardamos, por qué, con quién la compartimos y qué opciones tiene.',
    'Read the privacy notice'
        => 'Leer el aviso de privacidad',
]);
// Signed-in staff keep their full navigation.
page_header('Help and glossary', $viewer, 'help');
// The staff guide's main topics are listed in this page's contents for signed-in staff.
if ($viewer) { $staffGuideTopicsOnly = true; require __DIR__ . '/inc/staff_guide.php'; $staffGuideTopicsOnly = false; }
if (!$viewer) echo lang_toggle();
?>
<h1><?= t('Help and glossary') ?></h1>
<p><?= t('Use this guide to find your way around, fill in forms, and understand common terms.') ?></p>
<nav aria-label="<?= h(__('Help topics')) ?>"><ul>
  <?php if ($viewer): ?><li><a href="#staff-guide">CMS user guide for staff</a>
    <ul>
    <?php foreach (staff_guide_topics() as $sgId => [$sgTitle]): ?>
      <li><a href="#<?= h($sgId) ?>"><?= h($sgTitle) ?></a></li>
    <?php endforeach; ?>
    </ul></li>
  <li><a href="#whats-new">What's new in each release</a></li><?php endif; ?>
  <li><a href="#portal"><?= t('Your client portal') ?></a></li>
  <li><a href="#consent"><?= t('Signing a consent form') ?></a></li>
  <li><a href="#release"><?= t('Signing a release form') ?></a></li>
  <li><a href="#sign"><?= t('Signing a document') ?></a></li>
  <li><a href="#referral"><?= t('The referral form') ?></a></li>
  <li><a href="#survey"><?= t('The survey') ?></a></li>
  <li><a href="#forms"><?= t('Filling in forms') ?></a></li>
  <li><a href="#display"><?= t('Reading and navigation') ?></a></li>
  <li><a href="#terms"><?= t('Common terms') ?></a></li>
  <li><a href="#getting-help"><?= t('Getting help') ?></a></li>
  <li><a href="privacy.php"><?= t('Privacy notice (separate page)') ?></a></li>
</ul></nav>
<?php if ($viewer) require __DIR__ . '/inc/staff_guide.php'; ?>
<?php if ($viewer && can('admin')): // Administrators only (3.0.55). ?>
<section aria-labelledby="admin-guide"><h2 id="admin-guide">Administrator guide</h2>
<h3 id="admin-cron">The scheduled jobs</h3>
<p>The server runs these jobs by itself; System health lists each one, when it last ran, and whether it is late. Set them up again on any new server, with these times: the database backup at 2:15 a.m.; the off-site backup at 2:45 a.m.; the daily alerts at 7:00 a.m.; session reminders at 7:15 a.m. and 5:15 p.m.; progress reports at 7:30 a.m.; AT service reminders at 8:00 a.m.; email filing every 15 minutes; the watchdog every 10 minutes. The watchdog emails the backup address when the site, the database, a backup or any job stops.</p>
<h3 id="admin-graph">Renewing the Microsoft Graph email secret</h3>
<ol>
  <li>In Microsoft Entra, open App registrations, then the CMS app, then Certificates and secrets, and add a new client secret. Copy its value straight away.</li>
  <li>In the CMS, open Administration, Settings, Microsoft Graph email. Paste the secret and save: the system checks it with Microsoft before keeping it.</li>
  <li>On System health, enter the new secret's expiry date and send yourself a test email.</li>
  <li>Delete the old secret in Microsoft Entra.</li>
</ol>
<h3 id="admin-joining">Someone joining</h3>
<p>Open Administration, People and permissions, Add a team member. Choose their permission group, and leave the password empty: they are emailed an invitation to choose their own, which works for 7 days. Once signed in, they sign the agreements you have turned on (Staff agreements, below) from their Home page. Record the date of their privacy training on their user page. Both are renewed yearly; Compliance and the daily tasks remind you.</p>
<h3 id="admin-2fa-locked">Locked out of your authenticator app</h3>
<p>If someone loses the phone or the app that gives their sign-in codes, another administrator opens Administration, People and permissions, opens that person's user page and resets two-step verification; the person sets it up again at their next sign-in. If the only administrator is the one locked out, sign in to the server, go to the private folder's cron folder (where the scheduled jobs are) and run <code>php reset_2fa.php their@email</code>, putting the locked-out person's email address in place of their@email. It asks you to type the email again, then turns off the authenticator app and passkeys for that account, signs it out everywhere and records it in the audit log. Then sign in with your password and an emailed code, and set up the app again under My Account.</p>
<h3 id="admin-training">Staff training, credentials and leaving</h3>
<p>Open Administration, Staff training. A starting privacy training is there to edit: change what staff read and the quiz (start each question with ?, the right answer with *, each wrong answer with -), set the pass mark, tick On and save. Staff take it from their Home page or My training; every attempt is kept, and passing the privacy training records its date. Under Before client records open, choose whether new staff (the built-in choice), everyone after some days, or nobody waits for client records until their agreements and training are done. Staff credentials (Administration) lists everyone's certifications and checks; you are reminded 60 days before one expires. When someone is leaving, use Ask them to sign the exit acknowledgement on their user page (turn it on first under Staff agreements). The Staff compliance report lists everything, and downloads as a spreadsheet.</p>
<h3 id="admin-sign-offline">Signing with no signal</h3>
<p>Visiting a client where there is no signal? Before you go, open Documents to sign on the client in the iPhone or Android app and prepare the document. At the visit, open it from Ready to sign here and hand over the phone: the client signs as usual. The app keeps the signature safely on the phone and sends it, with the time it was signed, as soon as the phone is back online. A document can be signed within two days of being prepared. The phone still has to be unlocked by you before it returns to the app.</p>
<h3 id="admin-sign-here">Signing in person</h3>
<p>On a client's page, open Documents to sign, fill in what to sign and who signs (no email is needed), and choose Sign here now, in person. Hand over the device: the client reads the document and types their name to sign. In the iPhone, Android and Mac apps, the same is under Documents to sign on the client; there the client can also draw a signature, though the typed name is enough. A document started but not signed stays listed with Sign it now.</p>
<h3 id="admin-reports-425">Referral deadlines and the Agency scorecard</h3>
<p>Reports, Referral deadlines, shows how the referrals received in a period met each agency's deadlines to contact the person and to hold the first assessment, by agency, and lists each one late or overdue. Reports, Agency scorecard, puts one funding agency on one page for a period: referrals and deadlines met, clients served and hours, authorizations in use and those that ended with hours unused, what was invoiced and paid and how fast, what waits in its portal, and outcomes at closure. Both download as spreadsheets.</p>
<h3 id="admin-virus">Virus scanning</h3>
<p>If your server has ClamAV, turn on scanning in Settings, Security: enter clamd to use the ClamAV service, or its socket path, host and port, or the path of clamscan. Every upload, from staff, clients, counselors and the apps, is then scanned before it is kept. A file the scanner flags is refused, and so is one it cannot check because it is not answering, so nothing unchecked gets through; System health shows whether the scanner is answering.</p>
<h3 id="admin-files">Sharing files</h3>
<p>Clients can attach a file to a message on their portal, and VR counselors to a message about one of their clients on the counselor portal. Your reply in Messages can carry a new file or one already on the client's record; it is then shared with whoever the conversation is with. On a client's Documents tab, Share with client puts a document on their portal, and Share with counselor on the counselor portal (choose it again to stop sharing). Documents filed under Resource are shared with the client as before. Files from outside are limited to PDF, Word, Excel, text and image files of up to 15 MB, and every upload is checked to be the kind of file its name says.</p>
<h3 id="admin-custom-fields">Custom fields</h3>
<p>Open Administration, Custom fields, to add your own questions to client records: short or longer text, a number, a date, a choice from a list (one choice per line), or yes or no. Tick Required to make staff answer it, and Also ask it on the public referral form to ask referrers too (give a Spanish label for the Spanish form). The fields appear under More details on each client's edit page and on their record; answers on a referral are carried to the client when you accept it. Turn a field off rather than removing it: answers already given are kept.</p>
<h3 id="admin-vr-portal">VR portal</h3>
<p>Open Invoices, VR portal. It lists what is still to do in the VR agencies' own vendor portals, such as AWARE. Authorizations to accept: once you have accepted one in the portal, choose Accepted; if the agency sent it back, choose Returned by the agency and say what it asked for. Invoices to enter as payment requests: download them as a spreadsheet to enter from, then type the payment request number the portal gave, if any, and choose Entered. A request the agency rejects is marked with its reason, and entered again once fixed. Requests waiting to be paid show how long they have waited. Record payment on Invoices as before. On Funding agencies, add each agency's portal name and web address to get a link to it.</p>
<h3 id="admin-signatures">Documents to sign</h3>
<p>On a client's page, under Releases of information, open Documents to sign. Choose consent to services, an equipment loan agreement (for a device they have on loan) or another document you write, and who signs: the client or their parent or guardian. They get a private link by email, read the document and sign by typing their name. Signed documents are listed with their words, and noted on the client's record. A signed loan agreement records their acceptance of the loan. Change the wording of consent to services and loan agreements on Administration, Public wording.</p>
<h3 id="admin-deadlines">Referral deadlines</h3>
<p>On Funding agencies, set how many business days each agency gives you to contact a new referral (3 if blank) and to hold the first assessment once you accept it (10 if blank). A referral's agency is found from the counselor's agency name, or their email address. Its tasks are then due by those days, and the referral list says when each one must be contacted by.</p>
<h3 id="admin-offices">Offices</h3>
<p>Open Administration, Offices, and add each location with its address, phone and time zone (the time zone is used for a client with no state of their own). Put each staff member in an office on their user page, and each client on their edit page; a client you add starts in your own office. The client list and the Schedule's upcoming sessions then have an Office filter, and the client download has an Office column. Close an office rather than delete it: its staff and clients keep it until you move them. With no offices added, nothing about offices appears.</p>
<h3 id="admin-at-act">The Assistive Technology Act report</h3>
<p>Reports, Assistive Technology Act report, counts a federal fiscal year (October to September) as the Assistive Technology (AT) Act Annual Progress Report asks: device demonstrations (record each under Assistive technology services, Device demonstrations: the AT type shown, who took part and what they decided), short-term device loans (by AT type, why lent, who borrowed and, for loans to help decide, what was decided) and device reuse (devices redeployed under AT services, Device reuse, with their savings). Each device's AT type is chosen when it is added, or guessed from its category. Loans missing their details are listed at the end of the report to fill in. Download it as a spreadsheet for your report.</p>
<h3 id="admin-qbo">QuickBooks Online</h3>
<p>At developer.intuit.com, create an app for QuickBooks Online Accounting with the redirect address shown on Administration, QuickBooks, and enter its Client ID and secret on Settings, QuickBooks Online (tick the sandbox to try it with a test company first). Then choose Connect QuickBooks. Each morning, every submitted invoice is sent to QuickBooks, to its funding agency as the customer (or the client, for private pay), with lines for hours, mileage and expenses and the authorization number; VR invoices never carry the client's name. Payments you record in QuickBooks come back here as payments. Send invoices now does it at once, and the page lists any invoice QuickBooks would not take, with the reason. Intuit asks for the connection to be renewed every 100 days: the page says when.</p>
<h3 id="admin-outlook">Calendar sync and client self-booking</h3>
<p>Each staff member can put their sessions in a calendar of their own, chosen on My Account, My calendar: their Microsoft account, a CalDAV calendar (iCloud, Nextcloud, a cPanel email account's calendar, Fastmail) or a Google calendar. The Microsoft kind uses the Microsoft app set up for online meetings (Settings, Online meetings): in its Entra registration, add the delegated permission Calendars.ReadWrite, and choose there whether staff connect work accounts, personal Outlook.com accounts, or both (a personal account needs the app registered for personal accounts too; MICROSOFT-SETUP.md in the release has the steps). A CalDAV calendar needs only the server address, the user name and an app password; a Google calendar needs a service account key file from Google Cloud and the calendar shared with that account. Settings, Online meetings, decides whether events name the client's first name or just say Client session, for every kind. Test the connection on My Account says which calendar is reached and how many busy times it holds in the next 7 days. For self-booking, each staff member sets their hours on My Availability; an administrator turns self-booking on in the same page and sets the session length, how many hours ahead a booking must be, how many days ahead clients can see, and how many self-booked sessions a client can hold at once. A self-booked session is listed on the Schedule like any other, and the instructor is told.</p>
<h3 id="admin-timezone">Your time zone</h3>
<p>Open Settings, Time zone, and choose your organisation's main time zone. Every date and time on the site and in the apps' records is shown in it, the scheduled jobs (reminders, daily alerts) run by it, and Administration says when updates were last checked in it, with the zone's name. A client in another time zone gets their reminders and texts in their own time: set their state (and, if it differs from the state's usual zone, their time zone) on their edit page. System health shows the time zone in use.</p>
<h3 id="admin-errors">When something goes wrong</h3>
<p>If a page or a scheduled job fails, the watchdog emails the backup address within the hour, and System health lists the failures of the last 7 days by where they happened (never what was on the page; the server's PHP error log has the detail). For the steps when the site does not open, an update goes wrong, or the server is lost, see RUNBOOK.md in the release, which also explains restoring from the off-site backup.</p>
<h3 id="admin-updates">Software updates</h3>
<p>On Settings, Updates, set "Where to check for new versions" to <code>github</code>. Administration then says when a new version is out, and Software update installs it: choose Download and check the newest version (it checks the publisher's signature and lists what will change), make a database backup, tick that you have one, and choose Install. The files it replaces are copied first and put back if anything fails; your settings, uploads, icons and configuration are never replaced. If the page says the site cannot write some files, let the web server write its own files in your hosting control panel, or update by hand from the release's install bundle. If your scheduled jobs are not in the installer's cron folder, copy the new cron files by hand; the page says so.</p>
<h3 id="admin-phone-apps">Your own phone and Mac apps</h3>
<p>Open Administration, Phone apps. Upload your icon on Settings, Branding first if you want your own. Check the name under the icon, how screen readers say it, the sign-in title and the app ID (your web address backwards; keep it the same once your app is in a store), add your Apple team ID if you have one, and choose Download the app kit. The kit is the apps' source set to your organisation and this server, with BUILD-YOUR-APPS.md: the steps to build them and hand them to your staff through Google Play internal testing, TestFlight, or a direct download of the Android app. The Mac app is built from the same iPhone source, signed with your Developer ID, checked by Apple (notarized) and given to staff as a download. Apple and Google require your own developer accounts for that.</p>
<h3 id="admin-texting">Text messages</h3>
<p>Open Administration, Text messages, and follow its steps: make a Twilio account, buy a number that can send texts, complete its business texting registration (A2P 10DLC, which US carriers require), set the number's incoming-message address to the one shown there, and enter the Account SID, Auth Token and number on Settings, Text messages. Add your own mobile on My Account and send yourself a test. Then record each client's agreement on their edit page, under the phone number; a self-referral that ticked "OK to text" is recorded when it becomes a client. Texts wait for 8 a.m. to 8 p.m. in the client's time zone. A reply of C confirms the session; R and X become client requests for staff to act on; STOP stops all texts until the client replies START (staff cannot turn texts back on after STOP); anything else lands in the client's message thread. The log on the same page shows every text and whether it was delivered. A client whose state is not on their record could be anywhere in the US, so they are texted only while it is daytime in every US time zone (today, <?= h(sms_unknown_window()) ?>); add their state to text them in their own daytime.</p>
<h3 id="admin-agreements">Staff agreements</h3>
<p>Open Administration, Staff agreements. A starting confidentiality agreement is there to edit: change its text (a line starting with # is a heading, a line starting with - is a list item), tick On, and save. Each staff member then sees it on their Home page, reads it and signs by typing their name, on the website, the phone apps or the Mac app. The page lists who has signed, with each signed copy exactly as it read. Staff are asked again a year after signing, or when you change the text (tick "small correction" for a typo, so nobody signs again). Add other agreements, such as an acceptable use policy, the same way.</p>
<h3 id="admin-leaving">Someone leaving</h3>
<ol>
  <li>Open their user page in User management. Under "If they are leaving" it lists what they still hold.</li>
  <li>Use Caseload transfer to move it to one person: clients, open referrals and tasks, upcoming sessions, software licences, equipment reservations, group programs and access bookings. Open referrals go back to the queue when the receiver cannot open referrals, and sessions for clients outside a limited receiver's caseload stay to be rebooked.</li>
  <li>Uncheck Active and save. They are signed out at once, including on their phone.</li>
  <li>Disable their Microsoft 365 account. If you turn on the nightly Microsoft 365 check (Administration, People and permissions), the CMS switches off anyone disabled there by itself.</li>
</ol>
<h3 id="admin-own">Making the system your own</h3>
<p>Everything that names or describes your business is set on screen, under Administration:</p>
<ul>
  <li>Settings, Branding: the system's name, your organisation's name, the tagline and colours. Settings, App icon: a square picture for phones' home screens.</li>
  <li>Settings, Privacy notice: who runs the service, your address, the privacy laws you follow, your host, and whether the HIPAA rights section applies.</li>
  <li>Public wording: what your organisation does and what a guardian agrees to on the consent form, and an extra section of the privacy notice, in English and Spanish.</li>
  <li>Pricing rules, Funding agencies, Billing details, Referral form settings and Email templates: your rates, agencies, invoices, referral questions and emails.</li>
  <li>Lists and time limits: the choices forms offer (client types, note types, document categories, service types, primary technology, equipment categories, conditions and maintenance types, vision statuses, closure reasons, device request categories, incident and booking types, release choices, assessment and competency levels; values the system relies on always stay), and the percent and days behind authorization warnings, follow-ups, reminders, the documentation review, loans and links.</li>
  <li>The iPhone and Mac apps: their name, app IDs (CMS_BUNDLE_ID for the iPhone, CMS_MAC_BUNDLE_ID for the Mac) and server are set in one block at the top of ios/project.yml before building them (see README.md and MAC-APP.md). A build with no server asks each person for your web address at sign-in.</li>
  <li>Settings, Updates: where to check for new versions, or off.</li>
</ul>
<h3 id="admin-agency">Taking referrals from a new VR agency</h3>
<ol>
  <li>Open Administration, Funding agencies, Add an agency. Use the agency's name exactly as it should print on invoices.</li>
  <li>Choose its state and the usual time zone of its clients. Enter the email domain its counselors write from (for example blind.state.ia.us), so its authorization emails are matched to it.</li>
  <li>Enter the vendor number it gave you, your hourly and mileage rates for it, the days it has to pay, and the address invoices go to. Anything left blank uses Billing details, or the rate on each authorization.</li>
  <li>On each track, type the agency's name as Funding agency. A name typed differently in capitals is saved with the listed spelling; a new name appears under "On tracks but not set up" until you add it.</li>
</ol>
<p>Set each client's State on their edit page; their time zone follows unless you choose another. Their reminders, calendar invitations, portal and letters then give times in their own zone, and the schedule shows "Client's time" beside yours. Taking clients in another state may also need you to be an approved vendor there; check each agency's rules.</p>
<h3 id="admin-pricing">Setting your pricing rules</h3>
<p>Open Administration, Pricing rules. Set the personal hourly rate; whether training is free below a monthly income, and that income; the age under which a parent's income is used (0 for never); whether someone with an open VR case is always billed at the VR rate; what happens when staff set up free or personal-rate training for them (warn, refuse or say nothing); and who the public referral form asks about income and an open VR case. Each VR agency's own hourly and mileage rates (for example $40 an hour for one state and $60 for another) are set on Funding agencies and listed on Pricing rules; a new VR track with no rate typed uses its agency's rate.</p>
<h3 id="admin-meetings">Setting up Zoom and Microsoft Teams meeting links</h3>
<p>Each staff member connects their own account; you register the system with Zoom and Microsoft once. The return address each one asks for is shown below for this site.</p>
<ol>
  <li>Zoom: in the Zoom App Marketplace, choose Develop, Build App, General App, and make it user-managed. Add the redirect address <?= h(rtrim((string)cfg('base_url'), '/')) ?>/meeting_connect.php?provider=zoom (also in the allow list), and the scopes meeting:write:meeting and user:read:user. Copy the Client ID and Client secret into Settings, Online meetings.</li>
  <li>Microsoft Teams: in the Microsoft Entra admin center, App registrations, New registration (accounts in this organizational directory; or any directory and personal Microsoft accounts, when staff will connect Outlook.com calendars). Add a Web redirect address <?= h(rtrim((string)cfg('base_url'), '/')) ?>/meeting_connect.php?provider=microsoft. Under API permissions add Microsoft Graph delegated permissions OnlineMeetings.ReadWrite, Calendars.ReadWrite, User.Read, openid, email and offline_access. Under Certificates and secrets make a client secret. Copy the directory (tenant) ID, the application (client) ID and the secret value into Settings, Online meetings. Note when the secret expires, and replace it before then.</li>
  <li>Each person then opens My Account, Online meetings, and chooses Connect.</li>
</ol>
<p>The connections are kept encrypted with a key file, meeting_tokens.key, in the private directory beside config.php, never in the database. After restoring to another server, copy that file too, or everyone connects again. A moved session keeps its link; Zoom and Teams links work at any time.</p>
<h3 id="admin-misfiled">An email filed to the wrong client</h3>
<p>Email sent to the CMS mailbox is filed as a case note when the subject names exactly one client. If it went to the wrong record, open that note, copy its text into a note on the right client, then correct the wrong note with an addendum saying it was misfiled (notes lock after 30 days and keep their history). Email that could not be placed waits in the "Needs review (CMS)" folder of the mailbox.</p>
<h3 id="admin-groups">Permission groups</h3>
<p>Each person belongs to one group, which decides what they can open: clients, referrals, scheduling, billing, analytics, equipment, templates and administration. "Own caseload only" limits someone to the clients assigned to them: their reports, downloads and lists then show only those. Give each person the least they need; an instructor rarely needs billing or administration.</p>
<h3 id="admin-homework-ai">Turning on AI help for client homework</h3>
<p>It is off until you turn on "Client portal homework explanations" on the AI assistant page. Clients can then ask the AI to explain their homework, up to 10 times a day. Turn it on only after a signed business associate agreement with your AI provider is recorded on Vendor agreements, and tell clients not to type private information into the question.</p>
<h3 id="admin-recording">Turning on session recording in the apps and on the website</h3>
<p>It is off until you tick "Let staff record sessions in the phone and Mac apps, and on the website in Chrome or Edge" on the AI assistant page; the AI case note generator must be on too. Staff confirm each time that everyone agreed to be recorded, and each recording is in the audit log and on its note. The audio stays on the phone or Mac for <?= RECORDING_KEEP_DAYS ?> days and is turned into text there; only the text goes to your AI provider, when staff choose Generate structured note. With the note, the AI also drafts progress on the client's goals, follow-up tasks for the staff member and, from a recording, the session's hours; staff check each one, and none is saved until they save the note. On a Mac, staff can also record a call in Zoom, FaceTime, Microsoft Teams, Remote Incident Manager or a browser, together with their microphone: each Mac must allow the app under System Settings, Privacy &amp; Security, Screen &amp; System Audio Recording, System Audio Recording Only. Ask staff to wear headphones on calls. For Remote Incident Manager, turn on its voice conversation setting; the other computer's screen reader may then be heard in the recording.</p>
<p>Recording on the website (Chrome or Edge, on Windows or a Mac) also needs the speech files. On the AI assistant page, under Speech files for recording on the website, choose Install the speech files. The website downloads open-source speech software and the Whisper base English model (about 102 MB) from cdn.jsdelivr.net and huggingface.co, checks every file against a known checksum, and keeps them in its private folder; if the download stops part way, choose the button again. From then on each staff browser gets the files from this website only, and turns speech into text on the staff member's own computer. The audio stays in that browser, encrypted, for <?= RECORDING_KEEP_DAYS ?> days; the website receives only that everyone agreed, and the text when the note is drafted. Until the files are installed, the note form has no Record this session link.</p>
<h3 id="admin-incident">After a suspected privacy incident</h3>
<ol>
  <li>Record it straight away on Privacy incidents: what happened, when it was found, and which clients may be affected. The 60-day notice deadline starts when it was found.</li>
  <li>Contain it: sign the person out (User management), remove a lost phone's or Mac's access (Phones and Macs signed in to the app), or change a leaked password or secret.</li>
  <li>Decide with your privacy lead whether clients, the VR agency or regulators must be told, and record each notice on the incident.</li>
</ol>
</section>
<section aria-labelledby="restore"><h2 id="restore">Restoring from a backup</h2>
<p>Every night the server saves the database, and every Sunday it archives the uploaded documents. Every morning an encrypted copy is emailed to the backup address: on Mondays it holds the database and every document, on other days the database and the documents changed in the last eight days. Keep these emails for at least 90 days, and keep the backup password in your password manager: without it no backup can be opened. Each Monday the system also checks that the backup can be restored; the result is on System health.</p>
<p>If the server is lost:</p>
<ol>
  <li>Get a new hosting account with PHP 8.1 or newer and MariaDB, and create an empty database and its user.</li>
  <li>Save the newest backup email's attachment, and the newest Monday backup's attachment, to the new server.</li>
  <li>Copy the release's install bundle there and run, from the bundle's folder: php restore.php --zip=the-backup.zip --dsn="mysql:host=localhost;dbname=YOUR_DB;charset=utf8mb4" --db-user=YOUR_USER --private=/path/to/private --timezone=YOUR_TIME_ZONE. The time zone is required: use your organisation's time zone as it was on the old server's Settings page, for example America/Chicago. It asks for the backup password and the database password, and reports each step in plain sentences.</li>
  <li>Copy the key file meeting_tokens.key from the old server's private directory into the new private directory, readable only by the site's user. It is not in the backup. Without it, authenticator apps stop working and QuickBooks and the meeting accounts must be connected again.</li>
  <li>If you used a daily backup, also open the Monday backup with any ZIP tool and copy its uploads folder into the private directory, keeping the newer files.</li>
  <li>Open the new config.php in the private directory and fill in the empty values: the Microsoft Graph details (create a new client secret in Microsoft Entra if needed), the email addresses and your branding.</li>
  <li>Copy the application files into the website folder, sign in as an administrator, and open System health. Enter the Graph secret's expiry date there, send yourself a test email, and enter the AI key and the Microsoft sign-in secret again on the AI assistant and Federation pages: backups never hold them.</li>
  <li>Set up the scheduled jobs listed on System health (the cron table) on the new server.</li>
  <li>If email or sign-in does not work after the restore because of a value saved on the Settings page, add 'ignore_db_settings' => true to the app section of config.php, sign in, correct the value on Settings, then remove that line.</li>
</ol>
</section>
<?php endif; ?>
<?php if ($viewer): // Staff only (English, like the guide): what changed for a caseworker in each release, newest first.
    $releaseNotes = require __DIR__ . '/inc/release_notes.php'; ?>
<section aria-labelledby="whats-new"><h2 id="whats-new">What's new in each release</h2>
<p>What changed for staff, newest first. You are using version <?= h(APP_VERSION) ?>. The Dashboard shows a short notice for a new version until you choose Got it there.</p>
<?php foreach ($releaseNotes as $rnVersion => $rnBullets): ?>
<h3 id="whats-new-<?= h(str_replace('.', '-', (string)$rnVersion)) ?>">Version <?= h((string)$rnVersion) ?><?= (string)$rnVersion === APP_VERSION ? ' (the version you are using)' : '' ?></h3>
<ul>
<?php foreach ($rnBullets as $rnBullet): ?>
  <li><?= h($rnBullet) ?></li>
<?php endforeach; ?>
</ul>
<?php endforeach; ?>
</section>
<?php endif; ?>
<section aria-labelledby="portal"><h2 id="portal"><?= t('Your client portal') ?></h2>
<p><?= t('Your portal is a private page reached through the link we emailed you. Keep the link to yourself: anyone who has it can see your page. There is no password.') ?></p>
<p><?= t('The link works for 180 days. Only the newest link works: when we send you a new one, any older link stops working. If your link stops working, contact us for a new one.') ?></p>
<p><?= t('On the portal you can:') ?></p>
<ul>
  <li><?= t('See your upcoming sessions and your progress.') ?></li>
  <li><?= t('Mark practice and homework as done with the button “I\'ve done this”.') ?></li>
  <li><?= t('Log practice you did on your own.') ?></li>
  <li><?= t('Take practice quizzes your instructor gives you. There is no time limit, and you can take a quiz as many times as you like.') ?></li>
  <li><?= t('Ask for an appointment or other help.') ?></li>
  <li><?= t('Share a document with your instructor.') ?></li>
  <li><?= t('Send your instructor a message.') ?></li>
  <li><?= t('Update your contact information.') ?></li>
</ul>
<p><?= t('Each form on the portal is sent on its own. After you send one, a message at the top of the page says whether it went through. If the page was open for a long time, it may ask you to send the form again; what you typed is kept.') ?></p>
</section>
<section aria-labelledby="consent"><h2 id="consent"><?= t('Signing a consent form') ?></h2>
<p><?= t('A consent form lets a parent or guardian agree to services for a student. Read the agreement on the page. To sign, type the guardian\'s full name exactly as it is shown above the signature box, then choose “Sign and submit”. Typing the name is your electronic signature; nothing needs to be drawn or printed.') ?></p>
<?php // The limit an administrator set (Lists and time limits), put in after translation (4.29.0). ?>
<p><?= str_replace('{days}', (string)cms_number('sign_link_days'), t('After you sign, the page confirms it and a record is placed in the student\'s file. You can withdraw consent at any time by contacting us. A consent link stops working {days} days after it is sent; ask us for a new one if yours has expired.')) ?></p>
</section>
<?php // 4.45.0: the release and document-signing pages have help of their own (their footer link lands here). ?>
<section aria-labelledby="release"><h2 id="release"><?= t('Signing a release form') ?></h2>
<p><?= t('A release form asks your permission to share some of your information with a person or agency you know, such as your counselor. The page names who receives it, what is shared and why. You do not have to sign it.') ?></p>
<p><?= str_replace('{days}', (string)cms_number('sign_link_days'), t('To sign, type your full name as the page shows it, then choose “Sign and submit”. Typing your name is your electronic signature. You can withdraw a release later by contacting us. A release link stops working {days} days after it is sent; ask us for a new one if yours has expired.')) ?></p>
</section>
<section aria-labelledby="sign"><h2 id="sign"><?= t('Signing a document') ?></h2>
<p><?= t('We may email you a document to read and sign, such as a consent to services or an equipment loan agreement. Read the whole document on the page. If you have questions, reply to the email before you sign.') ?></p>
<p><?= str_replace('{days}', (string)cms_number('sign_link_days'), t('To sign, type your full name as the page shows it, then choose “Sign and submit”. The page then confirms that it was signed, and you can print or save it. A signing link stops working {days} days after it is sent; ask us for a new one if yours has expired.')) ?></p>
</section>
<section aria-labelledby="referral"><h2 id="referral"><?= t('The referral form') ?></h2>
<p><?= t('Anyone can use the referral form to request assistive technology services: a school, a medical provider, an agency, an employer, a family member, or the person themselves. Required fields are marked with an asterisk (*). If something is missing, a list of the problems appears at the top of the form, with a link to each field.') ?></p>
<p><?= t('After you send it, the page confirms that it was received. It shows your referral number and the date we will contact you by. Write down the number. If you have not heard from us by that date, email us and mention your referral number.') ?></p>
</section>
<section aria-labelledby="survey"><h2 id="survey"><?= t('The survey') ?></h2>
<p><?= t('After training, we may email you a short survey with three questions: how satisfied you are, how well the training met your goals, and any comments. The first two are required; comments are optional. You can answer it once, and your answers go to our team to improve our services.') ?></p>
</section>
<section aria-labelledby="forms"><h2 id="forms"><?= t('Filling in forms') ?></h2>
<p><?= t('Fields marked with an asterisk (*) or with the word (required) are required. Read the label and any instructions beside a field before entering information. Review the entries before choosing Save, Send, or Submit. Changing a list selection does not save it: use the button beside the list.') ?></p>
<p><?= t('If an error appears, read the message, correct the named field, and try again. A file field lets you choose a file from your device. After signing in again or reloading, you may need to choose the file again.') ?></p>
<p><?= t('For dates, use the format shown by your browser or its date picker. Search filters narrow the list; clear the filters to see more results. If you are unsure what a form is asking, contact the office using the email link at the bottom of the page before submitting.') ?></p>
</section>
<section aria-labelledby="display"><h2 id="display"><?= t('Reading and navigation') ?></h2>
<p><?= t('Near the top of each page is the heading “Low-vision controls”. Choose the button “Show display options” under it to choose colors and contrast. Open “Text size and reading options” for text up to 200%, extra spacing, a narrower reading width, highlighted links, and reduced motion. “Reset display” restores the defaults. Preferences are saved in this browser when storage is available. You can also use your browser’s zoom or your device’s high-contrast settings.') ?></p>
<p><?= t('Press Tab to move forward through links and controls, and Shift+Tab to move back. The “Skip to main content” link moves past the repeated navigation. Scrollable tables can receive keyboard focus so you can use arrow keys to read columns that are off screen.') ?></p>
</section>
<?php // Clients and guardians reach this list from the public pages' footer, so it is
// translated like the sections above: [term, Spanish term, meaning, Spanish meaning].
$glossary = [
    ['2FA — two-factor authentication (two-step sign-in)', '2FA — autenticación de dos factores (inicio de sesión en dos pasos)',
        'Signing in with two things: your password, then a 6-digit code from an email or an authenticator app.',
        'Iniciar sesión con dos cosas: su contraseña y luego un código de 6 dígitos de un correo o de una aplicación de autenticación.'],
    ['A2P 10DLC — application-to-person texting on a 10-digit long code', 'A2P 10DLC — mensajes de texto de aplicación a persona desde un número de 10 dígitos',
        'The registration United States phone carriers require before a business may send text messages from an ordinary phone number.',
        'El registro que exigen las compañías telefónicas de Estados Unidos antes de que una empresa pueda enviar mensajes de texto desde un número de teléfono común.'],
    ['AAC — augmentative and alternative communication', 'AAC — comunicación aumentativa y alternativa',
        'Devices and methods, such as speech-generating devices or symbol boards, that help a person communicate.',
        'Dispositivos y métodos, como los aparatos que generan voz o los tableros de símbolos, que ayudan a una persona a comunicarse.'],
    ['AI — artificial intelligence', 'AI — inteligencia artificial (IA)',
        'Software that drafts or suggests text. In this app its output is always a draft for staff to review; it never saves, sends, or changes a record by itself.',
        'Programas que redactan o sugieren texto. En esta aplicación, lo que producen es siempre un borrador que el personal revisa; nunca guardan, envían ni cambian un registro por sí mismos.'],
    ['AT — assistive technology', 'AT — tecnología de asistencia',
        'Tools or software that help a person perform an activity.',
        'Herramientas o programas que ayudan a una persona a realizar una actividad.'],
    ['Authorization', 'Autorización',
        'Approval for a service, often with an allowed number of hours or a spending limit.',
        'Aprobación de un servicio, a menudo con un número de horas permitido o un límite de gasto.'],
    ['BIRP — behavior, intervention, response, plan', 'BIRP — conducta, intervención, respuesta, plan',
        'A structured case-note format with one part for each of those four headings.',
        'Un formato estructurado de nota de caso, con una parte para cada uno de esos cuatro encabezados.'],
    ['CalDAV — Calendaring Extensions to WebDAV', 'CalDAV — extensiones de calendario para WebDAV',
        'A standard way for a calendar program, such as Apple Calendar, to read and change a calendar kept on a server.',
        'Una forma estándar para que un programa de calendario, como Calendario de Apple, lea y cambie un calendario guardado en un servidor.'],
    ['CART — Communication Access Realtime Translation', 'CART — subtitulado en tiempo real para el acceso a la comunicación',
        'Live captioning typed by a trained captioner during a meeting or session.',
        'Subtítulos en vivo que escribe una persona capacitada durante una reunión o sesión.'],
    ['Caseload', 'Carga de casos',
        'The clients assigned to a staff member.',
        'Los clientes asignados a un miembro del personal.'],
    ['CCTV — closed-circuit television (video magnifier)', 'CCTV — circuito cerrado de televisión (lupa electrónica)',
        'A desktop or portable camera and screen that enlarges print and objects.',
        'Una cámara con pantalla, de escritorio o portátil, que amplía textos impresos y objetos.'],
    ['Consent', 'Consentimiento',
        'A person\'s agreement to the activity described in a form.',
        'El acuerdo de una persona con la actividad descrita en un formulario.'],
    ['CSV — comma-separated values', 'CSV — valores separados por comas',
        'A plain spreadsheet file that Excel and QuickBooks open.',
        'Un archivo sencillo de hoja de cálculo que se abre en Excel y QuickBooks.'],
    ['Current value (book value)', 'Valor actual (valor en libros)',
        'What an item cost, reduced by an equal amount each month over its useful life, counted from its purchase date.',
        'Lo que costó un artículo, reducido en una cantidad igual cada mes durante su vida útil, contando desde la fecha de compra.'],
    ['Deliverable', 'Entregable',
        'A specific item or result required by a contract.',
        'Un artículo o resultado específico que exige un contrato.'],
    ['EFT — electronic funds transfer', 'EFT — transferencia electrónica de fondos',
        'A direct bank payment. Its reference number is recorded when an invoice is marked paid.',
        'Un pago bancario directo. Su número de referencia se registra cuando una factura se marca como pagada.'],
    ['HIPAA — Health Insurance Portability and Accountability Act', 'HIPAA — Ley de Portabilidad y Responsabilidad del Seguro Médico',
        'The United States law that protects the privacy of health information and gives people rights over their own records.',
        'La ley de Estados Unidos que protege la privacidad de la información de salud y da a las personas derechos sobre sus propios registros.'],
    ['HTML — HyperText Markup Language', 'HTML — lenguaje de marcado de hipertexto',
        'The format of web pages. A report downloaded as accessible HTML opens in a web browser and reads well with a screen reader.',
        'El formato de las páginas web. Un informe descargado como HTML accesible se abre en un navegador y se lee bien con un lector de pantalla.'],
    ['IP address — Internet Protocol address', 'Dirección IP — dirección de protocolo de internet',
        'The number that identifies a device or network on the internet. The audit log records it with each sign-in.',
        'El número que identifica un dispositivo o una red en internet. El registro de auditoría lo guarda con cada inicio de sesión.'],
    ['IPE — individualized plan for employment', 'IPE — plan individualizado de empleo',
        'A plan describing an employment goal and the services intended to help reach it.',
        'Un plan que describe una meta de empleo y los servicios destinados a ayudar a alcanzarla.'],
    ['JSON — JavaScript Object Notation', 'JSON — notación de objetos de JavaScript',
        'A plain text file format that programs use to exchange data, such as the key file for a Google calendar connection.',
        'Un formato de archivo de texto sencillo que los programas usan para intercambiar datos, como el archivo de clave de una conexión con un calendario de Google.'],
    ['KB — knowledge base', 'KB — base de conocimientos',
        'The collection of how-to articles and reference notes staff can search.',
        'La colección de artículos prácticos y notas de referencia en la que el personal puede buscar.'],
    ['MB — megabytes', 'MB — megabytes',
        'A measure of file size.',
        'Una medida del tamaño de un archivo.'],
    ['NPS — Net Promoter Score', 'NPS — índice neto de promotores',
        'A survey measure based on how likely people say they are to recommend a service.',
        'Una medida de encuesta basada en qué tan probable es, según las personas, que recomienden un servicio.'],
    ['OTP — one-time password', 'OTP — contraseña de un solo uso',
        'A temporary sign-in code. You can paste it into the code field.',
        'Un código temporal para iniciar sesión. Puede pegarlo en el campo del código.'],
    ['PAIP — purpose, assessment, intervention, plan', 'PAIP — propósito, evaluación, intervención, plan',
        'A structured case-note format with one part for each of those four headings.',
        'Un formato estructurado de nota de caso, con una parte para cada uno de esos cuatro encabezados.'],
    ['Passkey', 'Llave de acceso (passkey)',
        'A sign-in method that uses your device to approve access instead of typing an account password.',
        'Un método para iniciar sesión que usa su dispositivo para aprobar el acceso en lugar de escribir una contraseña.'],
    ['PDF — Portable Document Format', 'PDF — formato de documento portátil',
        'A common document file type that looks the same on any device.',
        'Un tipo de archivo de documento común que se ve igual en cualquier dispositivo.'],
    ['PO — purchase order', 'PO — orden de compra',
        'The order number a funder or purchaser issues for a device.',
        'El número de orden que emite un financiador o comprador para un dispositivo.'],
    ['Pre-ETS — pre-employment transition services', 'Pre-ETS — servicios de transición previos al empleo',
        'Services that help students with disabilities prepare for work and further education.',
        'Servicios que ayudan a estudiantes con discapacidades a prepararse para el trabajo y para continuar sus estudios.'],
    ['QR code — quick response code', 'Código QR — código de respuesta rápida',
        'A square pattern a phone camera can read. Equipment labels carry one that opens the item\'s record.',
        'Un patrón cuadrado que la cámara de un teléfono puede leer. Las etiquetas de equipo llevan uno que abre el registro del artículo.'],
    ['ROI — release of information', 'ROI — autorización para divulgar información',
        'In consent records, permission to share the information described in the release.',
        'En los registros de consentimiento, el permiso para compartir la información descrita en la autorización.'],
    ['RSA — Rehabilitation Services Administration', 'RSA — Administración de Servicios de Rehabilitación',
        'The agency name used in the app\'s service categories and reporting.',
        'El nombre de la agencia que se usa en las categorías de servicio y en los informes de la aplicación.'],
    ['RSA-911 — the Rehabilitation Services Administration\'s case service report', 'RSA-911 — el informe de servicios de casos de la Administración de Servicios de Rehabilitación',
        'The report state vocational rehabilitation agencies send to the federal government about each case. The RSA-911 export gives them matching figures.',
        'El informe que las agencias estatales de rehabilitación vocacional envían al gobierno federal sobre cada caso. La exportación RSA-911 les da cifras que coinciden.'],
    ['Serial number', 'Número de serie',
        'The manufacturer\'s unique number for one device.',
        'El número único que el fabricante asigna a un dispositivo.'],
    ['SID — string identifier', 'SID — identificador de cadena',
        'The account number of a text-message service account, entered once on Settings, Text messages.',
        'El número de cuenta de un servicio de mensajes de texto, que se escribe una vez en Ajustes, Mensajes de texto.'],
    ['SMART goal', 'Meta SMART',
        'A goal that is specific, measurable, achievable, relevant, and time-bound.',
        'Una meta específica, medible, alcanzable, relevante y con un plazo definido.'],
    ['SOAP — subjective, objective, assessment, plan', 'SOAP — subjetivo, objetivo, evaluación, plan',
        'A structured case-note format with one part for each of those four headings.',
        'Un formato estructurado de nota de caso, con una parte para cada uno de esos cuatro encabezados.'],
    ['Telepractice', 'Telepráctica',
        'A session provided remotely, such as through a video call.',
        'Una sesión que se presta a distancia, por ejemplo, por videollamada.'],
    ['VPAT — Voluntary Product Accessibility Template', 'VPAT — plantilla voluntaria de accesibilidad del producto',
        'A standard report of how well a product meets accessibility rules.',
        'Un informe estándar que indica en qué medida un producto cumple las reglas de accesibilidad.'],
    ['VR — vocational rehabilitation', 'VR — rehabilitación vocacional',
        'Services intended to help people with disabilities prepare for, find, or keep work.',
        'Servicios destinados a ayudar a personas con discapacidades a prepararse para un trabajo, encontrarlo o conservarlo.'],
    ['VRC — vocational rehabilitation counselor', 'VRC — consejero de rehabilitación vocacional',
        'A counselor who helps plan and coordinate vocational rehabilitation services.',
        'Un consejero que ayuda a planificar y coordinar los servicios de rehabilitación vocacional.'],
    ['WCAG — Web Content Accessibility Guidelines', 'WCAG — Pautas de Accesibilidad para el Contenido Web',
        'The international rules for making websites usable by people with disabilities. This website aims to meet version 2.2.',
        'Las reglas internacionales para que los sitios web puedan ser usados por personas con discapacidades. Este sitio web busca cumplir la versión 2.2.'],
    ['WPM — words per minute', 'WPM — palabras por minuto',
        'A typing or reading speed, such as a keyboarding goal of 30 WPM.',
        'Una velocidad de escritura o de lectura, como una meta de mecanografía de 30 WPM.'],
];
register_translations(array_merge(...array_map(fn(array $g): array => [$g[0] => $g[1], $g[2] => $g[3]], $glossary))); ?>
<section aria-labelledby="terms"><h2 id="terms"><?= t('Common terms') ?></h2>
<dl class="props">
<?php foreach ($glossary as [$term, , $meaning]): ?>
  <dt><?= t($term) ?></dt><dd><?= t($meaning) ?></dd>
<?php endforeach; ?>
</dl></section>
<section aria-labelledby="getting-help"><h2 id="getting-help"><?= t('Getting help') ?></h2>
<p><?= t('If you have a question, or something on this website does not work, email us. The address is at the bottom of every page, after “Questions? Email”. If you use the client portal, you can also send your instructor a message there.') ?></p>
<p><?= t('Tell us the name of the page and what went wrong. If you sent a referral, include your referral number. Please do not email private details, such as medical information or your portal link.') ?></p>
<p><?= t('Our privacy notice explains what information we keep, why, who we share it with, and your choices.') ?> <a href="privacy.php"><?= t('Read the privacy notice') ?></a></p>
</section>
<?php page_footer();
