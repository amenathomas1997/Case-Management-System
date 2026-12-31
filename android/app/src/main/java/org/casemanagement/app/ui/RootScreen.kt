package org.casemanagement.app.ui

import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.padding
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.filled.ArrowBack
import androidx.compose.material.icons.filled.DateRange
import androidx.compose.material.icons.filled.Home
import androidx.compose.material.icons.filled.List
import androidx.compose.material.icons.filled.Menu
import androidx.compose.material.icons.filled.Person
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.NavigationBarDefaults
import androidx.compose.material3.Scaffold
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.material3.TopAppBarDefaults
import androidx.compose.foundation.background
import androidx.compose.foundation.focusable
import androidx.compose.foundation.horizontalScroll
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.relocation.bringIntoViewRequester
import androidx.compose.ui.draw.drawBehind
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.layout.windowInsetsPadding
import androidx.compose.foundation.selection.selectable
import androidx.compose.foundation.selection.selectableGroup
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.runtime.remember
import androidx.compose.ui.Alignment
import androidx.compose.ui.draw.clip
import androidx.compose.ui.focus.FocusRequester
import androidx.compose.ui.focus.focusRequester
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.draw.alpha
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.foundation.verticalScroll
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.first
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.unit.dp
import androidx.navigation.NavGraph.Companion.findStartDestination
import androidx.navigation.NavHostController
import androidx.navigation.compose.NavHost
import androidx.navigation.compose.composable
import androidx.navigation.compose.currentBackStackEntryAsState
import androidx.navigation.compose.rememberNavController
import org.casemanagement.app.Api

/** Sign in, or the app: the tabs mirror the website's permission groups (the server enforces access either way). */
@Composable
fun RootScreen(api: Api, lock: org.casemanagement.app.AppLock? = null) {
    // 4.45.0 (AN20): what the app says without moving the person goes to the open window's status line (Aaa.kt, Spoken).
    androidx.compose.runtime.LaunchedEffect(Unit) { Spoken.run() }
    if (!api.isSignedIn && !api.reauthRequired) {
        LoginScreen(api)
        return
    }
    // 4.34.0: behind the app lock the screens stay (a half-written note is kept) but are neither
    // drawn nor reachable by TalkBack; the lock screen is a window above everything.
    val hidden = lock?.locked == true
    // 4.45.0: the app locking ends a proof of identity for administration (its id is held in memory only).
    androidx.compose.runtime.LaunchedEffect(hidden) { if (hidden) api.dropAdminProof() }
    // Every dialog under the lock stays open (what was typed is kept) but shows nothing (LockAware.kt).
    // 4.45.0 (W2-3): while the phone is handed over for signing in person the screens under the signing screen say
    // nothing to a screen reader either (a notice with a client's name is not read out to the person signing); they
    // are covered by the signing screen, and are as they were when staff unlock the phone.
    val handedOver = api.inPersonSigning != null
    androidx.compose.runtime.CompositionLocalProvider(LocalAppLocked provides hidden) {
        Box(Modifier.fillMaxSize().then(if (hidden) Modifier.alpha(0f).clearAndSetSemantics { } else if (handedOver) Modifier.clearAndSetSemantics { } else Modifier)) {
            // Another account starts from fresh screens; the same account signing back in keeps them.
            androidx.compose.runtime.key(api.userId) { MainScreen(api) }
        }
        // Signing in person: above every screen until staff unlock the phone (hidden too under the lock).
        InPersonSigningHost(api)
        if (api.reauthRequired) {
            // Above the open screens, which stay as they were (a half-written note is kept).
            androidx.compose.ui.window.Dialog(onDismissRequest = {}, properties = androidx.compose.ui.window.DialogProperties(usePlatformDefaultWidth = false, dismissOnBackPress = false)) {
                LoginScreen(api, reauth = true)
            }
        }
        CutShortNotice(api, waiting = hidden || handedOver || api.reauthRequired)
    }
    if (lock != null) {
        if (hidden) LockScreen(api, lock)
        lock.noLockWarning?.let { w ->
            // 4.45.0 (W2-8): a bare question: what is said while it is open waits, and is said once when it is answered.
            SpokenQuestion()
            androidx.compose.material3.AlertDialog(onDismissRequest = { lock.noLockWarning = null },
                title = { Text("No screen lock", modifier = Modifier.semantics { heading() }) }, text = { Text(w) },
                confirmButton = { TextButton(onClick = { lock.noLockWarning = null }) { Text("OK") } })
        }
    }
}

/**
 * 4.49.0: recordings the app closed on are told once, in a dialog that is read as it opens, when the app is next
 * open: never over the app lock, a phone handed over for signing, or Sign in (the iPhone app's rule and words).
 */
@Composable
private fun CutShortNotice(api: Api, waiting: Boolean) {
    var message by androidx.compose.runtime.saveable.rememberSaveable { mutableStateOf<String?>(null) }
    LaunchedEffect(api.userId, waiting, api.recordingsRecovered) {
        if (message != null || waiting || !api.recordingsRecovered || api.userId <= 0) return@LaunchedEffect
        val owner = api.userId; val server = api.base
        val found = kotlinx.coroutines.withContext(kotlinx.coroutines.Dispatchers.IO) { try { api.recordings.takeCutShort(owner, server) } catch (e: Exception) { emptyList() } }
        found.firstOrNull()?.let { message = org.casemanagement.app.RecordingRules.cutShortMessage(found.size, it.clientName, it.durationSeconds) }
    }
    val said = message ?: return
    if (waiting) return
    AlertDialog(onDismissRequest = { message = null },
        title = { Text(org.casemanagement.app.RecordingRules.CUT_SHORT_TITLE, modifier = Modifier.semantics { heading() }) }, text = { Text(said) },
        confirmButton = { TextButton(onClick = { message = null }) { Text("OK") } })
}

/**
 * 4.34.0: the app lock's screen, a full window above every screen and dialog: TalkBack lands on
 * "Client records are locked", then the Unlock button, which asks for the phone's own lock.
 */
@Composable
private fun LockScreen(api: Api, lock: org.casemanagement.app.AppLock) {
    var askSignOut by remember { mutableStateOf(false) }
    val activity = androidx.compose.ui.platform.LocalContext.current.findActivity() as? androidx.fragment.app.FragmentActivity
    val headingFocus = remember { FocusRequester() }
    val reader = rememberScreenReaderOn()
    androidx.compose.ui.window.Dialog(onDismissRequest = {}, properties = androidx.compose.ui.window.DialogProperties(
        usePlatformDefaultWidth = false, dismissOnBackPress = false, dismissOnClickOutside = false)) {
        Surface(Modifier.fillMaxSize(), color = MaterialTheme.colorScheme.background) {
            Column(Modifier.fillMaxSize().verticalScroll(androidx.compose.foundation.rememberScrollState()).padding(24.dp),
                horizontalAlignment = Alignment.CenterHorizontally, verticalArrangement = Arrangement.Center) {
                Text("Client records are locked", style = MaterialTheme.typography.headlineSmall, fontWeight = FontWeight.SemiBold, textAlign = TextAlign.Center,
                    modifier = Modifier.focusRequester(headingFocus).focusRing().focusable(reader).semantics { heading() })
                Text("Unlock with this phone's fingerprint, face or screen lock.", textAlign = TextAlign.Center, modifier = Modifier.padding(top = 12.dp))
                lock.problem?.let { p -> ErrorText(p) }
                androidx.compose.material3.Button(onClick = { activity?.let { lock.authenticate(it) } },
                    modifier = Modifier.padding(top = 16.dp).heightIn(min = 48.dp).focusRing(round = true)) { Text("Unlock") }
                // 4.34.0: the way out when the phone cannot check its own lock, in one sentence.
                Text("If this phone cannot unlock the app, sign out and sign in again with your password and code; anything waiting to send stays on this phone.",
                    textAlign = TextAlign.Center, modifier = Modifier.padding(top = 24.dp))
                androidx.compose.material3.OutlinedButton(onClick = { askSignOut = true }, modifier = Modifier.padding(top = 8.dp).heightIn(min = 48.dp).focusRing(round = true)) { Text("Sign out") }
            }
        }
        // Inside the lock's window, so it shows above it.
        val recordingsGo = recordingsSignOutWarning(api)
        if (askSignOut) Confirm("Sign out?", listOfNotNull(api.unsentSignaturesWarning, recordingsGo,
            "Open screens close, and you sign in again with your password and a code.").joinToString(" "), "Sign out",
            { lock.signedOut(); api.signOut() }, { askSignOut = false })
    }
    // TalkBack starts on the heading (read once, as focus lands there); Unlock is the next stop.
    LaunchedEffect(Unit) {
        delay(300)
        try { headingFocus.requestFocus() } catch (e: IllegalStateException) { /* not placed yet */ }
    }
}

private data class Tab(val route: String, val label: String, val icon: ImageVector)

@OptIn(ExperimentalMaterial3Api::class)
@Composable
private fun MainScreen(api: Api) {
    val nav = rememberNavController()
    LaunchedEffect(api.token.isNotEmpty()) { if (api.isSignedIn) { api.refreshMe(); api.flushQueue(); api.flushSignatures() } }
    val tabs = buildList {
        add(Tab("home", "Home", Icons.Filled.Home))
        if (api.can("clients")) add(Tab("clients", "Clients", Icons.Filled.Person))
        if (api.can("schedule")) add(Tab("schedule", "Schedule", Icons.Filled.DateRange))
        add(Tab("tasks", "Tasks", Icons.Filled.List))
        add(Tab("more", "More", Icons.Filled.Menu))
    }
    val entry by nav.currentBackStackEntryAsState()
    // 4.36.0: a route's optional query ("tasks?due={due}") is not part of its name.
    val route = entry?.destination?.route?.substringBefore('?') ?: "home"
    val isTab = tabs.any { it.route == route }
    // 4.36.0: the tab lit is the last tab shown (the one a screen was opened from), so a list opened
    // from Home keeps Home lit.
    var lastTab by androidx.compose.runtime.saveable.rememberSaveable { mutableStateOf("home") }
    androidx.compose.runtime.SideEffect { if (isTab && lastTab != route) lastTab = route }
    val tabRoute = if (isTab) route else lastTab
    // 4.31.0: a session's note says where you are: "Case note for Jane Doe, session on Oct 20".
    val sessionNote = (entry?.arguments?.getString("session")?.toIntOrNull() ?: 0) > 0
    // Each screen opened, by its back stack entry (two clients are two screens, though one route).
    val entryKey = entry?.id ?: "home"
    // 4.45.0 (2.4.2, 2.4.8): a screen that names itself once loaded ("Jordan Example", not "Client") wins.
    val title = ScreenTitles.byEntry[entryKey]
        ?: if (sessionNote) org.casemanagement.app.sessionNoteTitle(entry?.arguments?.getString("client"), entry?.arguments?.getString("subject"))
        else if (route.startsWith("note/") && route.contains("/edit/")) "Edit case note"
        else if (route.startsWith("note/") && route.contains("/addendum/")) "Add addendum"
        else titles[route.substringBefore('/')] ?: ""
    // The names go with the account: another account, or signing out, starts with none.
    androidx.compose.runtime.DisposableEffect(Unit) { onDispose { ScreenTitles.byEntry.clear() } }
    // 4.45.0: the title and a confirmation take focus only for a screen reader (not a keyboard or switch stop).
    val reader = rememberScreenReaderOn()
    val titleFocus = remember { FocusRequester() }
    val backDispatcher = androidx.activity.compose.LocalOnBackPressedDispatcherOwner.current?.onBackPressedDispatcher
    val noticeFocus = remember { FocusRequester() }
    // 4.30.0: the confirmation that takes focus on this screen (with the screen's name), if any.
    var flashFocused by remember { mutableStateOf(false) }
    // 4.45.0: this window's status line, so a message that stays on the screen is not a second stop while the line says it.
    val statusLine = remember { Any() }
    // 4.45.0: how a save ended while the app was locked or away (Saving.kt, Flash.say) is said once the person is back:
    // unlocked, in front and signed in. Never under the lock or the sign-in that an ended session asks for.
    // 4.45.0 (W2-3): nor while the phone is handed over for signing in person: it is said once staff have unlocked it.
    val backLocked = LocalAppLocked.current
    val backFront = org.casemanagement.app.AppFront.started
    val backHandedOver = org.casemanagement.app.AppFront.handedOver
    LaunchedEffect(backLocked, backFront, backHandedOver, api.reauthRequired, Flash.waiting) {
        if (Flash.waiting == 0 || backLocked || !backFront || backHandedOver || api.reauthRequired || !api.isSignedIn) return@LaunchedEffect
        delay(Flash.RETURN_SETTLE_MS)
        Flash.returned()
    }
    LaunchedEffect(entryKey) {
        val opened = android.os.SystemClock.uptimeMillis()
        // 4.45.0 (W2-4): the person moved on: what the status line said on the screen before goes (unless it was said in this very moment).
        Spoken.movedOn()
        // A confirmation left by a form shows on the screen it returns to, until another one opens.
        val p = Flash.pending
        if (p != null) { Flash.message = p; Flash.pending = null; Flash.shownOn = entryKey; Flash.live = false }
        // 4.45.0: how a save ended after its form was left (Saving.kt, Flash.say) came just as this screen opened: it stays here.
        else if (Flash.keptOnOpen(opened)) Flash.shownOn = entryKey
        else if (Flash.shownOn != entryKey) { Flash.message = null; Flash.shownOn = null; Flash.live = false }
        flashFocused = p != null
        // 4.30.0: a new screen is said, and TalkBack starts on it: on the confirmation when a form
        // just left one (read with the screen's name), otherwise on the title heading. An error
        // that already took focus on this screen keeps it.
        delay(300)
        if (ScreenFocus.claimedSince(opened)) return@LaunchedEffect
        // 4.45.0 (AN10): a screen that names itself once its record has loaded ("Jordan Example", not "Client") is
        // given until then, up to a second and a half, so TalkBack says the name. A slow or failed load gets the screen's kind.
        if (p == null && ScreenTitles.waitsForName(entry?.destination?.route) && ScreenTitles.byEntry[entryKey] == null) {
            kotlinx.coroutines.withTimeoutOrNull(ScreenTitles.NAME_WAIT_MS - 300) {
                androidx.compose.runtime.snapshotFlow { ScreenTitles.byEntry[entryKey] }.first { it != null }
            }
            // One frame, so the title bar shows the name before it takes focus.
            delay(50)
            if (ScreenFocus.claimedSince(opened)) return@LaunchedEffect
        }
        try { if (p != null) noticeFocus.requestFocus() else titleFocus.requestFocus() } catch (e: IllegalStateException) { /* not placed yet */ }
    }

    // 4.45.0: a launcher shortcut or a tapped reminder: nothing opens until the app is signed in and unlocked;
    // then the screen opens if the account may open it, with its title (or the sentence about it) focused.
    val locked = LocalAppLocked.current
    val asked = org.casemanagement.app.AppDestinations.pending
    val appContext = androidx.compose.ui.platform.LocalContext.current.applicationContext
    LaunchedEffect(asked, locked, api.isSignedIn, api.reauthRequired, api.meAnswered) {
        if (asked == null || locked || !api.isSignedIn || api.reauthRequired) return@LaunchedEffect
        // 4.45.0: what the account may use (the voice assistant) is known only once the server has answered in this
        // run of the app. Until then the request waits (this starts again when the answer comes); with no answer
        // after 10 seconds it says so, instead of "not available for this account".
        var unanswered = false
        if (org.casemanagement.app.AppDestinations.waitsForAccount(asked, api.meAnswered)) {
            delay(org.casemanagement.app.AppDestinations.ACCOUNT_WAIT_MS)
            unanswered = true
        }
        org.casemanagement.app.AppDestinations.take()
        val to = if (unanswered) null else org.casemanagement.app.AppDestinations.landing(asked, { api.can(it) }, api.aiHas("voice"))
        val here = nav.currentBackStackEntry?.destination?.route?.substringBefore('?')
        // 4.45.0: "Today's sessions" (the widget, the shortcut) is answered in words on the Schedule, as on the iPhone:
        // how many sessions today and when the next one starts, never a name.
        val say = if (unanswered) org.casemanagement.app.AppDestinations.NOT_ANSWERED
            else if (to == null) org.casemanagement.app.AppDestinations.NOT_ALLOWED
            else if (asked == org.casemanagement.app.AppDestinations.TODAY) org.casemanagement.app.TodayWidget.answer(appContext) ?: to.say
            else to.say
        if (to == null || here == to.route) {
            // Already there (or not allowed): said on this screen, which takes focus again.
            if (say != null) { Flash.message = say; Flash.shownOn = entryKey; flashFocused = true }
            delay(300)
            try { if (say != null) noticeFocus.requestFocus() else titleFocus.requestFocus() } catch (e: IllegalStateException) { /* not placed yet */ }
            return@LaunchedEffect
        }
        Flash.pending = say
        if (to.tab) nav.navigate(to.route) {
            popUpTo(nav.graph.findStartDestination().id) { saveState = true }
            launchSingleTop = true; restoreState = true
        } else nav.navigate(to.route) { launchSingleTop = true }
    }

    Scaffold(
        // 4.35.0: the title bar's Back goes through the system Back, so a form that asks before
        // discarding (or says it is still saving) asks here too.
        topBar = { TitleBar(title, showBack = !isTab, focus = titleFocus) { backDispatcher?.onBackPressed() ?: nav.popBackStack() } },
        bottomBar = {
            Box {
                TabBar(tabs, tabRoute) { t ->
                    nav.navigate(t.route) {
                        popUpTo(nav.graph.findStartDestination().id) { saveState = true }
                        launchSingleTop = true; restoreState = true
                    }
                }
                // 4.45.0 (W2-1): what a screen reader hears of the status line is the last item of the window, after the
                // tabs (in the corner, where it takes no room): no stop at all with nothing to say, and never between two things.
                SpokenVoice(statusLine, Modifier.align(Alignment.BottomEnd))
            }
        },
    ) { padding ->
        androidx.compose.runtime.CompositionLocalProvider(LocalStatusLine provides statusLine) {
        Column(Modifier.padding(padding).fillMaxSize()) {
            // Status lines, not refusals of something just pressed: read once, without moving the person.
            api.syncNotice?.let { n ->
                Box(Modifier.padding(horizontal = 16.dp)) { ErrorText(n, takeFocus = false) }
            }
            api.signingNotice?.let { n ->
                Box(Modifier.padding(horizontal = 16.dp)) { ErrorText(n, takeFocus = false) }
            }
            // 4.45.0: offline entries removed after 30 days are said once and stay until dismissed (the button names what it does).
            api.expiredNotice?.let { n ->
                Column(Modifier.padding(horizontal = 16.dp)) {
                    ErrorText(n, takeFocus = false)
                    SecondaryButton("Dismiss the notice about removed offline entries") { api.expiredNotice = null }
                }
            }
            // 4.45.0: a list shown from the copy kept on this phone (clients of a caseload, tracks for hours) says so.
            api.keptCopyNotice?.let { n ->
                Box(Modifier.padding(horizontal = 16.dp)) { ErrorText(n, takeFocus = false) }
            }
            // 4.45.0: a recording being made is said, with Stop, on every screen but the note form (which has its panel).
            if (route != "note" && route != "trackNote" && !route.startsWith("note/") && !route.startsWith("trackNote/")) Column(Modifier.padding(horizontal = 16.dp)) { RecordingBar() }
            // 4.45.0 (4.1.3): a recording that pauses, nears its limit or stops is said once, on whatever screen is open.
            RecordingNews()
            Flash.message?.let { m ->
                Box(Modifier.padding(horizontal = 16.dp)) {
                    // One said by itself (a save that ended after its form was left) never takes focus.
                    if (flashFocused && !Flash.live) Surface(color = MaterialTheme.colorScheme.primaryContainer, modifier = Modifier.fillMaxWidth().padding(vertical = 6.dp)) {
                        // Takes focus instead of the title, so it is read once and not cut off by the title.
                        Text(m, color = MaterialTheme.colorScheme.onPrimaryContainer,
                            modifier = Modifier.padding(12.dp).focusRequester(noticeFocus).focusRing().focusable(reader)
                                .semantics { contentDescription = if (title.isNotEmpty()) "$title. $m" else m })
                    } else if (Flash.live) Surface(color = MaterialTheme.colorScheme.primaryContainer, modifier = Modifier.fillMaxWidth().padding(vertical = 6.dp)) {
                        // Said once by the status line above (Flash.say); here it stays to be read again. 4.45.0: while the
                        // status line still holds the same words, that line is the one stop for a screen reader: this copy
                        // becomes a stop only once the line has let them go, so the message is never two stops in a row.
                        Text(m, color = MaterialTheme.colorScheme.onPrimaryContainer, modifier = Modifier.padding(12.dp).oneStopWith(m))
                    } else NoticeText(m)
                }
            }
            // 4.45.0 (W2-2): the screens take the room that is left, and the status line (what the app says without moving
            // the person) is at the foot of the window, under them: a message takes its room from the bottom of the part that
            // scrolls, so no row moves under a finger, and keeps that room until another screen opens.
            Box(Modifier.weight(1f).fillMaxWidth()) { Graph(api, nav) }
            SpokenLine(Modifier.padding(horizontal = 16.dp), statusLine, screen = entryKey)
        }
        }
    }
}

/**
 * The title bar (4.30.0): it grows with the title, so a long title at a large font size wraps
 * instead of being cut off. The title is the screen's heading and takes focus on each new screen.
 */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
private fun TitleBar(title: String, showBack: Boolean, focus: FocusRequester, onBack: () -> Unit) {
    // 4.45.0: with no screen reader on, the title is not a stop for the keyboard or Switch Access.
    val reader = rememberScreenReaderOn()
    Surface(color = MaterialTheme.colorScheme.surface) {
        Row(
            Modifier.fillMaxWidth().windowInsetsPadding(TopAppBarDefaults.windowInsets).heightIn(min = 64.dp).padding(horizontal = 4.dp),
            verticalAlignment = Alignment.CenterVertically,
        ) {
            if (showBack) IconButton(onClick = onBack, modifier = Modifier.focusRing(round = true)) { Icon(Icons.AutoMirrored.Filled.ArrowBack, contentDescription = "Back") }
            else Spacer(Modifier.width(12.dp))
            Text(
                title, style = MaterialTheme.typography.titleLarge, color = MaterialTheme.colorScheme.onSurface,
                modifier = Modifier.weight(1f).padding(horizontal = 8.dp, vertical = 8.dp)
                    .focusRequester(focus).focusRing().focusable(reader).semantics { heading() },
            )
        }
    }
}

/**
 * The tabs (4.30.0): the bar grows with its labels. Each tab is one stop, read as its label.
 * 4.45.0: a label is never broken in the middle of a word ("Schedul / e" at a large font size):
 * each tab is at least an equal share of the bar and as wide as its label needs, and when they no
 * longer all fit the bar scrolls sideways (the selected tab is brought into view). The selected tab
 * has a bar of the primary colour along its top, so it is not shown by a faint tint alone (1.4.1,
 * 1.4.11), and the tab with keyboard focus has the focus ring.
 */
@OptIn(androidx.compose.foundation.ExperimentalFoundationApi::class)
@Composable
private fun TabBar(tabs: List<Tab>, route: String, onPick: (Tab) -> Unit) {
    Surface(color = NavigationBarDefaults.containerColor, tonalElevation = NavigationBarDefaults.Elevation) {
        androidx.compose.foundation.layout.BoxWithConstraints(Modifier.fillMaxWidth().windowInsetsPadding(NavigationBarDefaults.windowInsets)) {
        val share = maxWidth / tabs.size.coerceAtLeast(1)
        val marker = MaterialTheme.colorScheme.primary
        Row(
            Modifier.horizontalScroll(androidx.compose.foundation.rememberScrollState()).heightIn(min = 80.dp).selectableGroup(),
            verticalAlignment = Alignment.CenterVertically,
        ) {
            tabs.forEach { t ->
                val selected = route == t.route
                val bring = remember { androidx.compose.foundation.relocation.BringIntoViewRequester() }
                LaunchedEffect(selected) {
                    if (selected) try { bring.bringIntoView() } catch (e: IllegalStateException) { /* not placed yet */ }
                }
                Column(
                    Modifier.widthIn(min = share).heightIn(min = 80.dp)
                        .bringIntoViewRequester(bring)
                        // 4.45.0: the ring is inside the tab (the bar cuts off anything outside it), and the label
                        // starts 6dp in, clear of the ring's 5dp.
                        .focusRing(inside = true)
                        .drawBehind { if (selected) drawRect(marker, size = androidx.compose.ui.geometry.Size(size.width, SELECTED_TAB_BAR_DP.dp.toPx())) }
                        .selectable(selected = selected, role = Role.Tab, onClick = { onPick(t) })
                        .padding(horizontal = TAB_SIDE_PADDING_DP.dp, vertical = 10.dp),
                    horizontalAlignment = Alignment.CenterHorizontally,
                    verticalArrangement = Arrangement.Center,
                ) {
                    Box(
                        Modifier.clip(RoundedCornerShape(16.dp))
                            .background(if (selected) MaterialTheme.colorScheme.primaryContainer else Color.Transparent)
                            .padding(horizontal = 20.dp, vertical = 4.dp),
                    ) {
                        Icon(t.icon, contentDescription = null, tint = if (selected) MaterialTheme.colorScheme.onPrimaryContainer else MaterialTheme.colorScheme.onSurfaceVariant)
                    }
                    Text(
                        t.label, style = MaterialTheme.typography.labelMedium, textAlign = TextAlign.Center,
                        fontWeight = if (selected) FontWeight.SemiBold else FontWeight.Normal,
                        color = if (selected) MaterialTheme.colorScheme.onSurface else MaterialTheme.colorScheme.onSurfaceVariant,
                        softWrap = false, maxLines = 1,
                        modifier = Modifier.padding(top = 4.dp, start = 6.dp, end = 6.dp),
                    )
                }
            }
        }
        }
    }
}

const val SELECTED_TAB_BAR_DP = 3
/** 4.45.0: a tab's label starts this far inside the tab, clear of the focus ring drawn inside its edge (5dp). */
const val TAB_SIDE_PADDING_DP = 6

private val titles = mapOf(
    "home" to "Home", "clients" to "Clients", "client" to "Client", "note" to "Add a case note", "hours" to "Log hours",
    "schedule" to "Schedule", "tasks" to "Tasks", "more" to "More", "admin" to "Administration", "adminSection" to "Administration", "adminUpdate" to "Software update", "pages" to org.casemanagement.app.PageRules.MENU_TITLE, "page" to org.casemanagement.app.PageRules.MENU_TITLE, "alerts" to "Alerts", "referrals" to "Referrals",
    "referral" to "Referral", "messages" to "Messages", "thread" to "Conversation", "account" to "My account", "recordings" to RECORDINGS_TITLE, "offline" to "Offline entries",
    "clientEdit" to "Client details", "track" to "Training track", "trackEdit" to "Track details", "report" to "Email the report", "newSession" to "Schedule a session",
    "newGroupSession" to "Schedule a group session", "offerTimes" to "Offer times", "assessments" to "Tech assessments",
    "equipment" to "Equipment", "followups" to "Device follow-ups", "docs" to "Documents and homework", "search" to "Search",
    "pipeline" to "Pipeline", "waitlist" to "Waitlist", "compliance" to "Compliance", "invoices" to "Invoices", "incidents" to "Incidents",
    "voice" to "Voice assistant", "clientAi" to "AI help", "aiTools" to "AI tools", "scored" to "Scored assessment", "scoredList" to "Scored assessments",
    "scoredNew" to "Give an assessment", "competency" to "Competencies", "at" to "AT services", "atRecord" to "AT service", "atEdit" to "AT service",
    "programs" to "Pre-ETS programs", "cohort" to "Cohort", "contracts" to "Grants and contracts", "contract" to "Contract", "bookings" to "Bookings",
    "procurement" to "Device procurement", "deviceRequest" to "Device request", "accommodations" to "Worksite accommodations", "worksite" to "Worksite assessment",
    "training" to "My training", "trainingTake" to "Training", "credentials" to "My credentials", "agreements" to "My agreements", "agreement" to "Agreement", "agreementCopy" to "Signed copy", "kb" to "Knowledge base", "kbEdit" to "Article", "counselors" to "Counselor portal", "portalRequests" to "Client requests", "utilization" to "Utilization", "docReview" to "Documentation review",
    "signatures" to "Documents to sign", "release" to "Release of information", "history" to "Status history",
    "closedSessions" to org.casemanagement.app.CaseworkWords.CLOSED, "practice" to org.casemanagement.app.CaseworkWords.PRACTICE,
    "noteVersions" to "Earlier versions", "aiQuality" to org.casemanagement.app.CaseworkWords.AI_QUALITY,
    "trackNote" to "Add a case note", "goal" to "Progress history", "equipmentItem" to "Equipment item", "reservations" to "Reservations", org.casemanagement.app.LabelScan.ROUTE to org.casemanagement.app.PageRules.SCAN_TITLE,
    "actions" to "Action center", "briefing" to "AI case briefing", "help" to "Help and glossary",
    "evalReport" to "Evaluation report", "deviceLetter" to "Justification letter", "worksiteReport" to "Recommendation report",
    "amendment" to "Burn-down", "letters" to "Write a letter", "timeline" to "Timeline", "atMatches" to "Find instructor matches",
    "tasksBulk" to "Complete several tasks", "taskList" to "Tasks", "availability" to "My availability", "privacyIncident" to "Report a privacy incident",
    "invoiceDocument" to "Invoice", "authorizations" to "Incoming authorizations", "authorization" to "Authorization email",
    "profitability" to "Service profitability", "dataQuality" to "Data quality", "docAudit" to "Documentation audit",
    // 4.45.0: practice quizzes; each screen names itself with the quiz and the client once loaded.
    "quiz" to "Practice quiz", "quizNew" to "New practice quiz", "quizAi" to "Draft a practice quiz with AI",
)

/** 4.36.0: an optional text argument of a route's query. */
private fun textArg(name: String, default: String? = null) =
    androidx.navigation.navArgument(name) { type = androidx.navigation.NavType.StringType; nullable = true; defaultValue = default }

/** The optional arguments of a session's note (4.31.0): text, so a missing one reads as empty. */
private val noteArgs = listOf("subject", "session", "client").map { name ->
    androidx.navigation.navArgument(name) { type = androidx.navigation.NavType.StringType; nullable = true; defaultValue = null }
}

private fun n0(e: androidx.navigation.NavBackStackEntry, k: String): Int = e.arguments?.getString(k)?.toIntOrNull() ?: 0

@Composable
private fun Graph(api: Api, nav: NavHostController) {
    NavHost(nav, startDestination = "home") {
        composable("home") { DashboardScreen(api, nav) }
        composable("clients") { ClientsScreen(api, nav) }
        composable("client/{id}") { ClientScreen(api, nav, it.arguments?.getString("id")?.toIntOrNull() ?: 0) }
        // 4.31.0: a session's note (from Complete, Write it now or Notes to write) carries its subject,
        // session and client's name; a plain "note/5" still opens an empty note.
        // 4.45.0 (3.3.6): each form screen is in FormScreen, so Back with something typed asks before discarding it.
        composable(org.casemanagement.app.NOTE_ROUTE, arguments = noteArgs) {
            FormScreen("this case note") { AddNoteScreen(api, nav, it.arguments?.getString("clientId")?.toIntOrNull() ?: 0, 0,
                it.arguments?.getString("session")?.toIntOrNull() ?: 0, it.arguments?.getString("subject") ?: "") }
        }
        // 4.34.0: editing a saved note, and an addendum to a locked one.
        composable("note/{clientId}/edit/{noteId}") {
            FormScreen("your changes to this case note") { AddNoteScreen(api, nav, n0(it, "clientId"), editNoteId = n0(it, "noteId")) }
        }
        composable("note/{clientId}/addendum/{noteId}") {
            FormScreen("this addendum") { AddNoteScreen(api, nav, n0(it, "clientId"), addendumTo = n0(it, "noteId")) }
        }
        composable("hours/{clientId}/{trackId}") {
            FormScreen("these hours") { LogHoursScreen(api, nav, it.arguments?.getString("clientId")?.toIntOrNull() ?: 0, it.arguments?.getString("trackId")?.toIntOrNull() ?: 0) }
        }
        composable("schedule") { ScheduleScreen(api, nav) }
        // 4.36.0: the Today panel and alerts open the list on a due filter.
        composable("tasks?due={due}", arguments = listOf(textArg("due", "any"))) { TasksScreen(api, nav, it.arguments?.getString("due") ?: "any") }
        // The same list opened from Today, My tasks or an alert: a screen of its own, with Back.
        composable("taskList?due={due}", arguments = listOf(textArg("due", "any"))) { TasksScreen(api, nav, it.arguments?.getString("due") ?: "any") }
        composable("tasksBulk?q={q}&due={due}", arguments = listOf(textArg("q", ""), textArg("due", "any"))) {
            BulkCompleteScreen(api, nav, it.arguments?.getString("q") ?: "", it.arguments?.getString("due") ?: "any")
        }
        composable("availability") { AvailabilityScreen(api) }
        composable("privacyIncident?kind={kind}&what={what}", arguments = listOf(textArg("kind"), textArg("what"))) {
            PrivacyIncidentScreen(api, nav, it.arguments?.getString("kind") ?: "", it.arguments?.getString("what") ?: "")
        }
        composable("more") { MoreScreen(api, nav) }
        composable("alerts") { AlertsScreen(api, nav) }
        composable("referrals") { ReferralsScreen(api, nav) }
        composable("referral/{id}") { ReferralScreen(api, nav, it.arguments?.getString("id")?.toIntOrNull() ?: 0) }
        composable("clientEdit/{id}") { FormScreen("what you typed in the client's details") { ClientEditScreen(api, nav, it.arguments?.getString("id")?.toIntOrNull() ?: 0) } }
        composable("track/{clientId}/{trackId}") { TrackScreen(api, nav, it.arguments?.getString("clientId")?.toIntOrNull() ?: 0, it.arguments?.getString("trackId")?.toIntOrNull() ?: 0) }
        composable("report/{clientId}/{trackId}") { SendReportScreen(api, nav, n0(it, "clientId"), n0(it, "trackId")) }
        // 4.37.0 (S13): an approved amendment request linked to the edit, with its reason filled in.
        // 4.38.0 (T6): a new track from an authorization email (auth = the email's id).
        composable("trackEdit/{clientId}/{trackId}?amend={amend}&reason={reason}&auth={auth}", arguments = listOf(textArg("amend", "0"), textArg("reason", ""), textArg("auth", "0"))) {
            FormScreen("what you typed in the track's details") { TrackEditScreen(api, nav, it.arguments?.getString("clientId")?.toIntOrNull() ?: 0, it.arguments?.getString("trackId")?.toIntOrNull() ?: 0,
                amendRequest = it.arguments?.getString("amend")?.toIntOrNull() ?: 0, reasonPrefill = it.arguments?.getString("reason") ?: "",
                authId = it.arguments?.getString("auth")?.toIntOrNull() ?: 0) }
        }
        composable("newSession") { FormScreen("this session") { NewSessionScreen(api, nav) } }
        // 4.35.0: a group session, times offered for a client's request, a client's tech assessments.
        composable("newGroupSession") { GroupSessionScreen(api, nav) }
        composable("offerTimes/{id}") { OfferTimesScreen(api, nav, n0(it, "id")) }
        composable("assessments/{clientId}") { TechAssessmentsScreen(api, n0(it, "clientId"), nav) }
        // 4.37.0 screens.
        composable("evalReport/{assessmentId}") { FormScreen("what you typed in this evaluation report") { EvalReportScreen(api, nav, n0(it, "assessmentId")) } }
        composable("deviceLetter/{id}?editable={editable}", arguments = listOf(textArg("editable", "0"))) { DeviceLetterScreen(api, n0(it, "id"), it.arguments?.getString("editable") == "1") }
        composable("worksiteReport/{id}") { WorksiteReportScreen(api, n0(it, "id")) }
        composable("amendment/{clientId}/{trackId}") { AmendmentScreen(api, nav, n0(it, "clientId"), n0(it, "trackId")) }
        composable("letters/{clientId}") { LettersScreen(api, nav, n0(it, "clientId")) }
        composable("timeline/{clientId}") { ClientTimelineScreen(api, n0(it, "clientId")) }
        composable("atMatches") { AtMatchesScreen(api) }
        composable("equipment") { EquipmentScreen(api, nav) }
        // 4.49.1: the equipment label scanner (asked for the camera on the Equipment screen, before it opens).
        composable(org.casemanagement.app.LabelScan.ROUTE) { LabelScanScreen(nav) }
        composable("equipmentItem/{id}") { EquipmentDetailScreen(api, it.arguments?.getString("id")?.toIntOrNull() ?: 0, nav) }
        composable("reservations") { ReservationsScreen(api) }
        composable(org.casemanagement.app.TRACK_NOTE_ROUTE, arguments = noteArgs) {
            FormScreen("this case note") { AddNoteScreen(api, nav, it.arguments?.getString("clientId")?.toIntOrNull() ?: 0, it.arguments?.getString("trackId")?.toIntOrNull() ?: 0,
                it.arguments?.getString("session")?.toIntOrNull() ?: 0, it.arguments?.getString("subject") ?: "") }
        }
        composable("goal/{id}/{text}") { GoalHistoryScreen(api, it.arguments?.getString("id")?.toIntOrNull() ?: 0, it.arguments?.getString("text") ?: "") }
        composable("actions") { ActionCenterScreen(api, nav) }
        // 4.49.0: the daily casework on the server's new actions (V449Screens.kt).
        composable("closedSessions") { ClosedSessionsScreen(api, nav) }
        composable("practice/{clientId}/{homeworkId}") { PracticeScreen(api, n0(it, "clientId"), n0(it, "homeworkId")) }
        composable("noteVersions/{id}") { NoteVersionsScreen(api, n0(it, "id")) }
        composable("aiQuality") { AiQualityScreen(api) }
        composable("briefing/{clientId}") { BriefingScreen(api, it.arguments?.getString("clientId")?.toIntOrNull() ?: 0) }
        composable("help") { HelpScreen(api) }
        composable("followups") { FollowupsScreen(api) }
        composable("docs/{clientId}") { DocumentsScreen(api, it.arguments?.getString("clientId")?.toIntOrNull() ?: 0, nav) }
        // 4.45.0: practice quizzes (ClientQuizzes.kt): a draft's form or an assigned quiz's results, a new quiz on a track, and the AI draft form.
        composable("quiz/{id}") { FormScreen(QUIZ_FORM_WHAT) { QuizScreen(api, nav, n0(it, "id")) } }
        composable("quizNew/{trackId}") { FormScreen(QUIZ_FORM_WHAT) { QuizScreen(api, nav, 0, n0(it, "trackId")) } }
        composable("quizAi/{trackId}") { FormScreen(QUIZ_AI_FORM_WHAT) { QuizAiScreen(api, nav, n0(it, "trackId")) } }
        composable("search") { SearchScreen(api, nav) }
        composable("pipeline") { PipelineScreen(api, nav) }
        composable("waitlist") { WaitlistScreen(api) }
        composable("compliance") { ComplianceScreen(api, nav) }
        // 4.38.0 (T2, T5): one invoice (from search), and the invoice itself.
        composable("invoices?id={id}", arguments = listOf(textArg("id", "0"))) { InvoicesScreen(api, nav, it.arguments?.getString("id")?.toIntOrNull() ?: 0) }
        composable("invoiceDocument/{id}") { InvoiceDocumentScreen(api, n0(it, "id"), nav) }
        // 4.38.0 (T6, T14, T15).
        composable("authorizations") { AuthorizationsScreen(api, nav) }
        composable("authorization/{id}") { AuthorizationReviewScreen(api, nav, n0(it, "id")) }
        composable("profitability") { ProfitabilityScreen(api) }
        composable("dataQuality") { DataQualityScreen(api, nav) }
        composable("docAudit") { DocAuditScreen(api, nav) }
        composable("incidents") { IncidentsScreen(api, nav) }
        val n = { e: androidx.navigation.NavBackStackEntry, k: String -> e.arguments?.getString(k)?.toIntOrNull() ?: 0 }
        // 4.45.0: opened from a training track, the assistant knows the track too ("log an hour on this track").
        composable("voice/{clientId}/{name}?track={track}&title={title}", arguments = listOf(textArg("track", "0"), textArg("title", ""))) {
            VoiceScreen(api, nav, n(it, "clientId"), it.arguments?.getString("name") ?: "", it.arguments?.getString("track")?.toIntOrNull() ?: 0, it.arguments?.getString("title") ?: "")
        }
        composable("clientAi/{clientId}") { ClientAiScreen(api, nav, n(it, "clientId")) }
        composable("aiTools?tool={tool}", arguments = listOf(textArg("tool", ""))) { AiToolsScreen(api, it.arguments?.getString("tool") ?: "", nav) }
        composable("scoredList/{clientId}") { ScoredAssessmentsScreen(api, nav, n(it, "clientId")) }
        composable("scored/{id}") { ScoredAssessmentScreen(api, n(it, "id")) }
        composable("scoredNew/{clientId}") { ScoredNewScreen(api, nav, n(it, "clientId")) }
        composable("competency/{clientId}") { CompetencyScreen(api, n(it, "clientId")) }
        composable("at") { AtServicesScreen(api, nav) }
        composable("at/{kind}") { AtListScreen(api, nav, it.arguments?.getString("kind") ?: "") }
        composable("atRecord/{id}") { AtRecordScreen(api, nav, n(it, "id")) }
        composable("atEdit/{kind}/{id}/{parent}") { FormScreen("what you typed in this AT service") { AtEditScreen(api, nav, it.arguments?.getString("kind") ?: "", n(it, "id"), n(it, "parent")) } }
        composable("programs") { ProgramsScreen(api, nav) }
        composable("cohort/{id}") { CohortScreen(api, n(it, "id")) }
        composable("contracts") { ContractsScreen(api, nav) }
        composable("contract/{id}") { ContractScreen(api, n(it, "id")) }
        composable("bookings") { BookingsScreen(api) }
        composable("procurement") { ProcurementScreen(api, nav) }
        composable("deviceRequest/{id}") { DeviceRequestScreen(api, n(it, "id"), nav) }
        composable("accommodations") { AccommodationsScreen(api, nav) }
        composable("worksite/{id}") { WorksiteScreen(api, nav, n(it, "id")) }
        composable("kb") { KnowledgeScreen(api, nav) }
        composable("kb/{id}") { KnowledgeArticleScreen(api, nav, n(it, "id")) }
        composable("kbEdit/{id}") { FormScreen("what you typed in this article") { KnowledgeEditScreen(api, nav, n(it, "id")) } }
        composable("counselors") { CounselorsScreen(api) }
        composable("portalRequests") { PortalRequestsScreen(api, nav) }
        composable("utilization") { UtilizationScreen(api) }
        composable("docReview") { DocReviewScreen(api, nav) }
        composable("agreements") { AgreementsScreen(api, nav) }
        composable("training") { TrainingListScreen(api, nav) }
        composable("trainingTake/{id}") { FormScreen(TRAINING_ANSWERS_WHAT) { TrainingTakeScreen(api, nav, n(it, "id")) } }
        composable("credentials") { CredentialsScreen(api) }
        composable("agreement/{id}") { AgreementScreen(api, nav, n(it, "id")) }
        composable("agreementCopy/{id}") { AgreementCopyScreen(api, n(it, "id")) }
        composable("messages") { MessagesScreen(api, nav) }
        // 4.34.0: opened on the channel with the unread messages.
        composable("thread/{clientId}?channel={channel}", arguments = listOf(androidx.navigation.navArgument("channel") { type = androidx.navigation.NavType.StringType; nullable = true; defaultValue = null })) {
            ThreadScreen(api, it.arguments?.getString("clientId")?.toIntOrNull() ?: 0, it.arguments?.getString("channel") ?: "client")
        }
        composable("signatures/{clientId}") { SignaturesScreen(api, n(it, "clientId")) }
        composable("release/{clientId}") { ReleaseRequestScreen(api, nav, n(it, "clientId")) }
        composable("history/{clientId}") { StatusHistoryScreen(api, n(it, "clientId")) }
        composable("account") { AccountScreen(api, nav) }
        // 4.45.0: Administration. A section's own query travels in memory (AdminNav), never in the route.
        composable("admin") { AdminHomeScreen(api, nav) }
        composable("adminSection/{section}?k={k}", arguments = listOf(androidx.navigation.navArgument("k") { type = androidx.navigation.NavType.IntType; defaultValue = 0 })) {
            FormScreen(ADMIN_FORM_WHAT) { AdminSectionScreen(api, nav, it.arguments?.getString("section").orEmpty(), it.arguments?.getInt("k") ?: 0) }
        }
        composable("adminUpdate") { AdminUpdateScreen(api, nav) }
        // 4.49.0: website pages in the app. The list, and one page: the administration screen, told that it shows a
        // website page. A page's query travels in memory (AdminNav), never in the route.
        composable("pages") { PagesHomeScreen(api, nav) }
        composable("page/{page}?k={k}", arguments = listOf(androidx.navigation.navArgument("k") { type = androidx.navigation.NavType.IntType; defaultValue = 0 })) {
            FormScreen(org.casemanagement.app.PageRules.FORM_WHAT) {
                AdminSectionScreen(api, nav, it.arguments?.getString("page").orEmpty(), it.arguments?.getInt("k") ?: 0, org.casemanagement.app.PageFamily.PAGE)
            }
        }
        // 4.45.0: the session recordings kept on this phone.
        composable("recordings") { RecordingsScreen(api, nav) }
        composable("offline") { OfflineScreen(api, nav) }
    }
}
