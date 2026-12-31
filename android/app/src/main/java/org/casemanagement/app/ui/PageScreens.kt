package org.casemanagement.app.ui

import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.platform.LocalContext
import androidx.navigation.NavHostController
import kotlinx.coroutines.launch
import org.casemanagement.app.AdminRules
import org.casemanagement.app.Api
import org.casemanagement.app.ApiException
import org.casemanagement.app.PageFamily
import org.casemanagement.app.PageRules
import org.casemanagement.app.PageTarget
import org.casemanagement.app.parsePages
import org.casemanagement.app.parseTracks

/*
 * 4.49.0: website pages in the app: the list ("Reports, billing and more" on More), and the ways
 * in from the app's own screens (a client's file, an invoice, a report, the equipment pages). A
 * page itself is drawn by the administration screen (AdminScreens.kt), told that it shows a
 * website page; nothing of that screen is copied here.
 *
 * Kept nowhere: the list and a page's answer live in memory for their screen. A file a page sends
 * is kept only as a client's downloaded document is (Api.page), to be offered to another app.
 */

/** Whether the server has website pages for the apps (an unknown version counts as new enough: the server answers either way). */
fun pagesOffered(api: Api): Boolean = serverAtLeast(api.serverVersion, PageRules.SERVER)

/** The route of a website page's screen: [query] is the page's own, [part] the one heading of it to show. Both travel in memory. */
fun pageRoute(page: String, query: Map<String, String> = emptyMap(), part: String? = null): String =
    AdminNav.route(page, query, family = PageFamily.PAGE, part = part)

/** "Reports, billing and more": the pages this person may open, under a heading for each group, in the server's order. */
@Composable
fun PagesHomeScreen(api: Api, nav: NavHostController) {
    val state = rememberLoaded(api.userId) { parsePages(api.page("pages").reply) }
    // Dropped while the app is locked and read again after, as the list of administration sections is.
    val locked = LocalAppLocked.current
    LaunchedEffect(locked) { if (locked) state.data = null else if (state.data == null && !state.loading) state.reload() }
    Show(state, PageRules.LIST_WHAT) { home ->
        Page {
            if (home.pages.isEmpty()) Text(PageRules.NONE)
            home.groups.forEach { (group, pages) ->
                Heading(group.ifBlank { PageRules.OTHER_GROUP })
                // One stop for each page: its title, then what it is for.
                pages.forEach { p -> ListRow(listOfNotNull(p.title, p.summary.takeIf { it.isNotBlank() }), action = "open it", onClick = { nav.navigate(pageRoute(p.id)) }) }
            }
        }
    }
}

/**
 * A link to a client's record opens the app's own client screen; where the person may not use
 * that screen, the website's client page in the app.
 */
fun openClientRecord(api: Api, nav: NavHostController, id: Int) {
    if (id > 0) nav.navigate(if (api.can("clients")) "client/$id" else pageRoute("client", mapOf("id" to id.toString())))
}

/**
 * A link to a track opens the app's own track screen, which is reached through the track's
 * client: the client's id when the track is among the person's active tracks (as the iPhone
 * finds it), 0 when it is not (the screen then offers the track on the website).
 */
suspend fun trackOwner(api: Api, trackId: Int): Int = parseTracks(api.call("tracks")).firstOrNull { it.id == trackId }?.clientId ?: 0

/**
 * Downloads the file a website page answers with and offers it to another app, as a client's
 * downloaded document is offered. Returns what to say: (the notice "Downloaded NAME.", an error).
 * A page that answers with something that is not a file is not taken for one.
 */
suspend fun downloadPageFile(api: Api, context: android.content.Context, page: String, query: Map<String, String>, nav: NavHostController? = null): Pair<String?, String?> = try {
    val answer = api.page(PageFamily.PAGE.read, AdminRules.readBody(PageTarget(PageFamily.PAGE, page, query)), AdminRules.DOWNLOAD_WAIT_MS, expectFile = true)
    val f = answer.file
    // 4.49.0: a described page came in place of the file (an administrator must confirm it is them first): it opens as a
    // page, handed what was read; nothing is said here. After the proof that screen reads it again and the file arrives.
    val instead = if (f == null && nav != null) PageRules.pageInsteadOfFile(answer.reply, page, query) else null
    when {
        f != null -> PageRules.downloaded(f.name) to openDownloaded(context, f.file)
        instead != null && nav != null -> { nav.navigate(AdminNav.route(instead.section, instead.query, family = PageFamily.PAGE, page = instead)); null to null }
        else -> null to PageRules.notAFile(answer.reply)
    }
} catch (e: ApiException) {
    null to (e.message ?: PageRules.NOT_A_FILE)
}

/**
 * A button on one of the app's own screens that downloads a page's file ([label]: "Download the
 * client's file (ZIP)"). Its result is said once, just above it: "Downloaded NAME.", or why not.
 */
@Composable
fun PageDownloadButton(api: Api, label: String, page: String, query: Map<String, String>, nav: NavHostController? = null) {
    val context = LocalContext.current
    val scope = rememberCoroutineScope()
    var busy by remember { mutableStateOf(false) }
    var notice by remember { mutableStateOf<String?>(null) }
    var error by remember { mutableStateOf<String?>(null) }
    var presses by remember { mutableIntStateOf(0) }
    NoticeText(notice)
    ErrorText(error, focusKey = presses)
    SecondaryButton(if (busy) PageRules.DOWNLOADING else label) {
        if (busy) return@SecondaryButton
        busy = true; notice = null; error = null
        scope.launch {
            try {
                val (said, problem) = downloadPageFile(api, context, page, query, nav)
                notice = said; error = problem
                if (problem != null) presses++
            } finally { busy = false }
        }
    }
}

/** A button on one of the app's own screens that opens a website page in the app. */
@Composable
fun PageOpenButton(nav: NavHostController, label: String, page: String, query: Map<String, String> = emptyMap(), part: String? = null) {
    SecondaryButton(label) { nav.navigate(pageRoute(page, query, part)) }
}
