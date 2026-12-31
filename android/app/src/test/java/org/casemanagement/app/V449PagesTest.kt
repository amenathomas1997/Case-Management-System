package org.casemanagement.app

import org.casemanagement.app.ui.INVOICE_PAYMENTS_NOTE_PAGES
import org.casemanagement.app.ui.QUEUED_OUTCOME_HIDES
import org.casemanagement.app.ui.adminLoading
import org.casemanagement.app.ui.serverAtLeast
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import java.io.File

/**
 * 4.49.0: website pages in the app. The administration renderer draws a second family of pages
 * (pages, page_read, page_save); a page may answer with a file. The examples are the contract's
 * shapes, with made-up names.
 */
class V449PagesTest {
    private val app = File("src/main/java/org/casemanagement/app")
    private fun code(name: String) = File(app, name).readText().replace(Regex("/\\*[\\s\\S]*?\\*/"), "").lines().joinToString("\n") { it.substringBefore("//") }

    private val proofOff = """{"proved":false,"seconds_left":0,"lasts_minutes":10,"code_kind":"authenticator","code_waiting":false,"code_seconds_left":0,"microsoft":false}"""

    /** A website page as page_read answers it for an administrator who has not just proved who they are. */
    private val page = """{"ok":true,"section":"invoices","query":{"status":"Draft"},"title":"Invoices","messages":[],"as_admin":false,"admin_parts":true,"proof":$proofOff,
      "blocks":[
        {"type":"heading","level":2,"text":"Unbilled work","anchor":"unbilled-h"},
        {"type":"link","label":"Download for QuickBooks","section":"invoices","query":{"export":"qbo"}},
        {"type":"link","label":"Billing settings","section":"settings","query":{"tab":"billing"},"family":"admin"},
        {"type":"link","label":"Jordan Example","section":"client","query":{"id":"7"},"native":"client","id":7},
        {"type":"link","label":"Typing track","section":"track","query":{"id":"12"},"native":"track","id":12},
        {"type":"link","label":"Jordan Example, assessments","section":"client","query":{"id":"7","tab":"assessments"}},
        {"type":"link","label":"Track on the website","url":"https://example.invalid/track.php?id=12&edit=1","external":true},
        {"type":"link","label":"Not a record","section":"client","query":{"id":"0"},"native":"client","id":0},
        {"type":"link","label":"Not a screen","section":"vendors","query":{},"native":"vendor","id":3},
        {"type":"table","caption":"Invoices","columns":["Number","Client"],
         "rows":[{"title":"INV-0007","values":[{"label":"Client","text":"Jordan Example"},{"label":"Status","text":"Draft"}],
           "links":[{"label":"Invoice INV-0007 as a file","section":"invoice_pdf","query":{"invoice":"7"}}],
           "forms":[{"type":"form","id":"f2","section":"invoices","method":"post","query":{},"hidden":{"csrf":"t","id":"7"},
             "fields":[{"type":"link","label":"Jordan Example","section":"client","query":{"id":"7"},"native":"client","id":7}],
             "actions":[{"label":"Void INV-0007","name":"void","value":"1","style":"danger","proof":true}]}]}]},
        {"type":"form","id":"f1","section":"invoices","method":"get","query":{},"hidden":{},
         "fields":[{"type":"text","id":"q","name":"q","label":"Invoice number or client","value":""}],
         "actions":[{"label":"Apply filters","name":null,"style":"primary"},{"label":"Download as a spreadsheet","name":"csv","value":"1","style":"secondary"}]},
        {"type":"form","id":"f3","section":"equipment_import","method":"post","query":{},"hidden":{"csrf":"t"},"has_file":true,
         "fields":[{"type":"file","id":"csv","name":"csv","label":"CSV file","required":true,"accept":[".csv","text/csv"]}],
         "actions":[{"label":"Check the file","name":"preview","value":"1","style":"primary"}]},
        {"type":"form","id":"f4","section":"settings","method":"post","query":{},"hidden":{"csrf":"t"},"family":"admin",
         "fields":[{"type":"text","id":"rate","name":"rate","label":"Rate","value":"60"}],
         "actions":[{"label":"Save the rate","name":"save","value":"1","style":"primary","proof":true}]}
      ]}"""

    private fun parsed() = parseAdminPage(JSONObject(page), family = PageFamily.PAGE)
    private fun form(id: String) = parsed().forms.first { it.id == id }

    /* ---------- The two families ---------- */

    @Test fun theTwoFamiliesAskTheirOwnActions() {
        assertEquals(listOf("admin_section", "admin_save", "section"), PageFamily.ADMIN.let { listOf(it.read, it.save, it.key) })
        assertEquals(listOf("page_read", "page_save", "page"), PageFamily.PAGE.let { listOf(it.read, it.save, it.key) })
        assertEquals(setOf("pages", "page_read", "page_save"), PageRules.ACTIONS)
        // Unmarked, a link or a form is of the page it came in; only a marked one is of the other family.
        assertEquals(PageFamily.PAGE, PageFamily.of(null, PageFamily.PAGE))
        assertEquals(PageFamily.ADMIN, PageFamily.of("admin", PageFamily.PAGE))
        assertEquals(PageFamily.ADMIN, PageFamily.of(null, PageFamily.ADMIN))
        assertEquals(PageFamily.PAGE, PageFamily.of("something later", PageFamily.PAGE))
    }

    @Test fun theListOfPagesKeepsTheServersGroupsAndOrder() {
        val home = parsePages(JSONObject("""{"ok":true,"proof":$proofOff,"pages":[
          {"id":"invoices","title":"Invoices","summary":"Create invoices from unbilled work","group":"Billing","admin":false},
          {"id":"vr_portal","title":"VR portal tracker","summary":"","group":"Billing","admin":false},
          {"id":"exports","title":"Spreadsheet downloads","summary":"Every list","group":"Reports","admin":false},
          {"id":"audit","title":"Audit log","summary":"Who did what, and when","group":"Administration","admin":true},
          {"title":"No id"}]}"""))
        assertEquals(listOf("Billing", "Reports", "Administration"), home.groups.map { it.first })
        assertEquals(listOf("invoices", "vr_portal"), home.groups[0].second.map { it.id })
        assertTrue(home.pages.last().admin); assertFalse(home.pages.first().admin)
        assertEquals(4, home.pages.size)
        assertNotNull(home.proof)
        // Someone who is not an administrator gets no proof; an empty list is said in the contract's words.
        val none = parsePages(JSONObject("""{"ok":true,"pages":[]}"""))
        assertTrue(none.pages.isEmpty()); assertNull(none.proof)
        assertEquals("No more pages are available to your account.", PageRules.NONE)
    }

    /* ---------- The new keys of a described page ---------- */

    @Test fun aPageSaysWhetherItWasDrawnWithAnAdministratorsPowers() {
        val p = parsed()
        assertEquals(PageFamily.PAGE, p.family); assertFalse(p.asAdmin); assertTrue(p.adminParts)
        assertEquals("invoices", p.section); assertEquals(mapOf("status" to "Draft"), p.query)
        val withPowers = parseAdminPage(JSONObject("""{"ok":true,"section":"letters","title":"Letters","blocks":[],"as_admin":true,"admin_parts":true}"""), family = PageFamily.PAGE)
        // Drawn with the powers: nothing more to confirm, whatever else the answer says.
        assertTrue(withPowers.asAdmin); assertFalse(withPowers.adminParts)
        // For anyone who is not an administrator the keys are absent; and an administration section never has them.
        val staff = parseAdminPage(JSONObject("""{"ok":true,"section":"letters","title":"Letters","blocks":[]}"""), family = PageFamily.PAGE)
        assertFalse(staff.asAdmin); assertFalse(staff.adminParts)
        val section = parseAdminPage(JSONObject("""{"ok":true,"section":"settings","title":"Settings","blocks":[],"as_admin":true,"admin_parts":true}"""))
        assertEquals(PageFamily.ADMIN, section.family); assertFalse(section.asAdmin); assertFalse(section.adminParts)
        assertEquals("Confirm it is you to see the administrator parts of this page", PageRules.ADMIN_PARTS)
        assertEquals("Parts of this page are shown only to an administrator who has just confirmed who they are. Enter your account password, then " +
            "the 6-digit code from your authenticator app. It lasts 10 minutes, on this phone only. Confirming changes nothing by itself.",
            PageRules.adminPartsWhy(parseAdminProof(JSONObject(proofOff))))
        assertTrue(PageRules.adminPartsWhy(AdminProof(lastsMinutes = 15)).contains("It lasts 15 minutes, on this phone only."))
        // After the proof the page is read again, and what came of it is said once; a cancelled proof says the administration sentence.
        assertEquals("Confirmed. The administrator parts of this page are shown now.", PageRules.PARTS_SHOWN)
        assertEquals("The server did not show the administrator parts of this page. Try confirming again, or use the website.", PageRules.PARTS_NOT_SHOWN)
        val screen = code("ui/AdminScreens.kt")
        assertTrue(screen.contains("proved = { np -> noteProof(np); if (!loading) { partsAsked = true; load(api) } }"))
        assertTrue(screen.contains("if (partsAsked) { if (page?.asAdmin == true) notice = PageRules.PARTS_SHOWN else fail(null, PageRules.PARTS_NOT_SHOWN) }"))
        assertTrue(screen.contains("cancelled = { notice = AdminRules.PROOF_CANCELLED }"))
        // A page that arrives while the app is locked is not opened; a file waits for the unlock; a screen whose page was only a file offers it again by name.
        assertEquals("The app locked before the page arrived, so it was not opened. Choose it again.", PageRules.LOCKED_MEANWHILE)
        assertTrue(screen.contains("if (locked) m.problem(PageRules.LOCKED_MEANWHILE)"))
        assertTrue(screen.contains("if (file != null && !locked) { m.downloaded = null; openDownloaded(context, file.file)"))
        assertEquals("Download it again", PageRules.FILE_ONLY_AGAIN)
        assertTrue(screen.contains("SecondaryButton(\"\${PageRules.FILE_ONLY_AGAIN}: \${m.onlyFile}\") { m.load(api) }"))
        assertEquals("That page could not be opened.", PageRules.READ_FAILED)
        assertTrue(PageRules.adminPartsWhy(AdminProof(codeKind = "email")).contains("the 6-digit code that is emailed to you"))
    }

    @Test fun theScanOfLinksSaysHowEachOpens() {
        val links = parsed().links
        fun link(label: String) = links.first { it.label == label }
        // Every link is found: the page's own, a table row's, and the one inside a row's form.
        assertEquals(10, links.size)
        assertEquals(2, links.count { it.label == "Jordan Example" })
        // A website page, read with page_read (its answer may be a file).
        assertEquals(PageRules.Opens.PAGE, PageRules.opens(link("Download for QuickBooks")))
        assertEquals(PageRules.Opens.PAGE, PageRules.opens(link("Invoice INV-0007 as a file")))
        assertEquals(PageFamily.PAGE, link("Invoice INV-0007 as a file").family)
        // family "admin": an administration section, opened by the administration screens.
        assertEquals(PageRules.Opens.SECTION, PageRules.opens(link("Billing settings")))
        assertEquals(PageFamily.ADMIN, link("Billing settings").family)
        // native: the app's own screen for the record.
        link("Jordan Example").let { assertEquals(PageRules.Opens.RECORD, PageRules.opens(it)); assertEquals("client", it.native); assertEquals(7, it.nativeId) }
        link("Typing track").let { assertEquals(PageRules.Opens.RECORD, PageRules.opens(it)); assertEquals("track", it.native); assertEquals(12, it.nativeId) }
        // A link to the record with other parameters stays a page; one with no number, or to a record the app has no screen for, is not "native".
        assertEquals(PageRules.Opens.PAGE, PageRules.opens(link("Jordan Example, assessments")))
        assertNull(link("Not a record").native); assertEquals(PageRules.Opens.PAGE, PageRules.opens(link("Not a record")))
        assertNull(link("Not a screen").native); assertEquals(0, link("Not a screen").nativeId)
        // external: the browser.
        link("Track on the website").let { assertEquals(PageRules.Opens.ADDRESS, PageRules.opens(it)); assertTrue(it.external) }
        // In an administration section nothing changes: its links are sections.
        val admin = parseAdminPage(JSONObject("""{"ok":true,"section":"settings","title":"Settings","blocks":[{"type":"link","label":"Users","section":"users","query":{}}]}"""))
        assertEquals(PageRules.Opens.SECTION, PageRules.opens(admin.links.single()))
    }

    @Test fun aFormIsSentByItsOwnFamily() {
        // A page's form: page_save, its id under "page"; with the administrator's powers only when the page was drawn with them.
        val f = form("f2")
        assertEquals(PageFamily.PAGE, f.family)
        val plain = AdminRules.saveBody(f, f.actions[0], emptyMap())
        assertEquals("invoices", plain.getString("page")); assertFalse(plain.has("section")); assertFalse(plain.has("as_admin"))
        assertEquals("7", plain.getJSONObject("post").getString("id")); assertEquals("1", plain.getJSONObject("post").getString("void"))
        assertTrue(AdminRules.saveBody(f, f.actions[0], emptyMap(), asAdmin = true).getBoolean("as_admin"))
        // A form marked family "admin" on a page is an administration section's: admin_save, "section", and never as_admin.
        val a = form("f4")
        assertEquals(PageFamily.ADMIN, a.family)
        val body = AdminRules.saveBody(a, a.actions[0], mapOf("rate" to "65"), asAdmin = true)
        assertEquals("settings", body.getString("section")); assertFalse(body.has("page")); assertFalse(body.has("as_admin"))
        assertEquals("admin_save", a.family.save); assertEquals("page_save", f.family.save)
        // The screen sends every save from one place, by the form's family, and says as_admin from the page it shows.
        val screen = code("ui/AdminScreens.kt")
        assertEquals(1, Regex("\\.family\\.save\\b").findAll(screen).count())
        assertTrue(screen.contains("AdminRules.saveBody(form, action, entered.toMap(), asAdmin = page?.asAdmin == true)"))
    }

    @Test fun aGetFormIsARead() {
        // A report's filter: its fields become the page's query, read with page_read (never page_save).
        val f = form("f1")
        assertTrue(f.isFilter); assertEquals(PageFamily.PAGE, f.family)
        val q = AdminRules.filterQuery(f, f.actions[1], mapOf("q" to "jordan"))
        assertEquals(mapOf("q" to "jordan", "csv" to "1"), q)
        val read = AdminRules.readBody(PageTarget(PageFamily.PAGE, "invoices", q))
        assertEquals("invoices", read.getString("page")); assertEquals("1", read.getJSONObject("query").getString("csv")); assertFalse(read.has("part"))
        // One part of a long page; an administration section has no parts and reads as before.
        assertEquals("records-h", AdminRules.readBody(PageTarget(PageFamily.PAGE, "client", mapOf("id" to "7"), "records-h")).getString("part"))
        val section = AdminRules.readBody(PageTarget(PageFamily.ADMIN, "users", emptyMap(), "x"))
        assertEquals("users", section.getString("section")); assertFalse(section.has("part")); assertFalse(section.has("query"))
        // On the screen: the filter's place is taken up only when its page has come (a file leaves the page and its filter as they are).
        val screen = code("ui/AdminScreens.kt")
        assertTrue(screen.contains("load(api, to = PageTarget(form.family, to, AdminRules.filterQuery(form, action, entered.toMap()), part.takeIf { to == section && form.family == family }))"))
        assertTrue(screen.contains("val t = to ?: PageTarget(family, section, query, part)"))
    }

    @Test fun aSaveAnswersAsAnAdministrationSaveDoesWithThePagesOwnKeys() {
        fun out(json: String, status: Int = 200) = AdminRules.outcome(JSONObject(json), status, false, JSONObject(json).optString("error"), "invoices", emptyMap(), PageFamily.PAGE)
        // An empty message: the app says nothing of its own, and follows "next".
        val quiet = out("""{"ok":true,"message":"","messages":[],"next":{"section":"client","page":"client","query":{"id":"7","tab":"assessments"},"anchor":null}}""") as SaveOutcome.Saved
        assertEquals("", quiet.message)
        assertEquals(AdminNext("client", mapOf("id" to "7", "tab" to "assessments"), null, PageFamily.PAGE), quiet.next)
        assertNull(quiet.page)
        // "next" may be marked: an administration section, or a record the app has its own screen for.
        val toAdmin = out("""{"ok":true,"message":"Saved.","next":{"section":"users","query":{},"anchor":"list-h","family":"admin"}}""") as SaveOutcome.Saved
        assertEquals(PageFamily.ADMIN, toAdmin.next?.family); assertEquals("list-h", toAdmin.next?.anchor)
        val toRecord = out("""{"ok":true,"message":"Saved.","next":{"section":"client","query":{"id":"7"},"native":"client","id":7}}""") as SaveOutcome.Saved
        assertEquals("client", toRecord.next?.native); assertEquals(7, toRecord.next?.nativeId)
        // The page drew itself in the answer: shown, as a page of this family (with its as_admin).
        val drawn = out("""{"ok":true,"message":"The page is shown again.","next":null,"title":"Invoices","as_admin":true,"blocks":[{"type":"link","label":"Export","section":"export","query":{}}]}""") as SaveOutcome.Saved
        assertEquals("The page is shown again.", drawn.message)
        assertTrue(drawn.page!!.asAdmin); assertEquals(PageFamily.PAGE, drawn.page!!.links.single().family); assertEquals("invoices", drawn.page!!.section)
        // No message key at all is "Done.", as before; and an administration save's empty message stays "Done.".
        assertEquals("Done.", (out("""{"ok":true}""") as SaveOutcome.Saved).message)
        assertEquals("Done.", (AdminRules.outcome(JSONObject("""{"ok":true,"message":""}"""), 200, false, "", "settings", emptyMap()) as SaveOutcome.Saved).message)
        // Refused with the fields' errors; the proof asked again; a step only the website does.
        val refused = out("""{"ok":false,"error":"Amount: enter a number.","errors":{"amount":"Enter a number."}}""", 422) as SaveOutcome.Refused
        assertEquals(mapOf("amount" to "Enter a number."), refused.errors)
        assertTrue(out("""{"ok":false,"error":"Confirm it is you.","proof_required":true,"proof":$proofOff}""", 403) is SaveOutcome.NeedsProof)
        assertEquals("https://example.invalid/invoices.php", (out("""{"ok":false,"error":"That step is done on the website.","website_only":true,"url":"https://example.invalid/invoices.php"}""", 409) as SaveOutcome.Website).url)
        // No answer: said in the page's word, and never sent again.
        val unknown = AdminRules.outcome(null, 0, true, "", "invoices", emptyMap(), PageFamily.PAGE) as SaveOutcome.Unknown
        assertTrue(unknown.message.contains("Read the page again to see what the server has now"))
        assertEquals(AdminRules.UNKNOWN_RESULT, AdminRules.unknownResult(PageFamily.ADMIN))
        assertTrue(AdminRules.rereadAfterUnknown(PageFamily.PAGE).contains("The page below was read again"))
        assertTrue(AdminRules.rereadAfterUnknown(PageFamily.ADMIN).contains("The section below was read again"))
        assertEquals("Loading this section…", adminLoading(PageFamily.ADMIN)); assertEquals("Loading this page…", adminLoading(PageFamily.PAGE))
        // On the screen an empty message is no notice, and the next page then says its own.
        val screen = code("ui/AdminScreens.kt")
        assertTrue(screen.contains("notice = out.message.ifEmpty { null }"))
        assertTrue(screen.contains("load(api, keepNotice = out.message.isNotEmpty(), anchor = next?.anchor, to = to)"))
    }

    /* ---------- A file answer ---------- */

    @Test fun aFileIsToldFromJsonByItsHeadersAlone() {
        assertTrue(PageRules.isFile("attachment; filename=\"invoices_quickbooks_20261231.csv\"", "text/csv; charset=utf-8"))
        assertTrue(PageRules.isFile("attachment; filename=\"client_file_Jordan_Example_20261231.zip\"", "application/zip"))
        assertTrue(PageRules.isFile("inline; filename=\"report.html\"", "text/html"))
        // No type at all is still a file; JSON never is, whatever else the answer says.
        assertTrue(PageRules.isFile("attachment; filename=\"a.pdf\"", null))
        assertFalse(PageRules.isFile("attachment; filename=\"a.json\"", "application/json; charset=utf-8"))
        assertFalse(PageRules.isFile("attachment", "application/problem+json"))
        // Without the header it is not a file: an ordinary answer, or some other server's page (which is then refused as unreadable).
        assertFalse(PageRules.isFile(null, "application/json")); assertFalse(PageRules.isFile("", "text/html")); assertFalse(PageRules.isFile(null, "application/pdf"))
        // It is decided before the body is read, and the file goes to disk from the stream.
        val api = code("Api.kt")
        val decided = api.indexOf("PageRules.isFile(conn.getHeaderField(\"Content-Disposition\"), conn.contentType)")
        assertTrue(decided > 0 && decided < api.indexOf("val text = stream?.bufferedReader(Charsets.UTF_8)"))
        assertTrue(api.contains("into.receive(conn.getHeaderField(\"Content-Disposition\"), conn.inputStream)"))
    }

    @Test fun aFilesNameIsTheHeadersMadeSafe() {
        assertEquals("invoices_quickbooks_20261231.csv", PageRules.fileName("attachment; filename=\"invoices_quickbooks_20261231.csv\""))
        assertEquals("report.pdf", PageRules.fileName("attachment; filename=report.pdf"))
        assertEquals("outcome report.pdf", PageRules.fileName("attachment; filename*=UTF-8''outcome%20report.pdf"))
        // Never a path, never a hidden file, never characters a file name should not have.
        assertEquals("passwd", PageRules.fileName("attachment; filename=\"../../etc/passwd\""))
        assertEquals("a_b_.csv", PageRules.fileName("attachment; filename=\"a<b>.csv\""))
        assertEquals("profile", PageRules.fileName("attachment; filename=\".profile\""))
        assertEquals("download", PageRules.fileName("attachment")); assertEquals("download", PageRules.fileName(null)); assertEquals("download", PageRules.fileName("attachment; filename=\"...\""))
        // A long name is cut to 80 characters and keeps its ending (the ending says what kind of file it is).
        PageRules.fileName("attachment; filename=\"" + "a".repeat(200) + ".csv\"").let { assertEquals(80, it.length); assertTrue(it.endsWith("a.csv")) }
        assertEquals("Downloaded invoices_quickbooks_20261231.csv.", PageRules.downloaded("invoices_quickbooks_20261231.csv"))
    }

    @Test fun aFileIsStreamedToDiskAndNothingIsLeftAfterAFailure() {
        val folder = File(System.getProperty("java.io.tmpdir"), "pages-test-" + System.nanoTime())
        try {
            val sink = PageFileSink(folder) { true }
            sink.receive("attachment; filename=\"list.csv\"", "name,hours\nJordan Example,2\n".byteInputStream())
            val f = sink.file!!
            assertEquals("list.csv", f.name); assertEquals("name,hours\nJordan Example,2\n", f.readText())
            assertEquals(listOf("list.csv"), folder.list()!!.toList())
            // The same name again takes its place (no pile of copies).
            PageFileSink(folder) { true }.also { it.receive("attachment; filename=\"list.csv\"", "new".byteInputStream()) }
            assertEquals("new", File(folder, "list.csv").readText())
            // The account changed meanwhile: nothing of it stays.
            sink.discard(); assertNull(sink.file); assertTrue(folder.list()!!.isEmpty())
            // A stream that stops part-way leaves nothing behind.
            val broken = object : java.io.InputStream() {
                var n = 0
                override fun read(): Int = if (n++ < 10) 'x'.code else throw java.io.IOException("cut")
            }
            val cut = PageFileSink(folder) { true }
            try { cut.receive("attachment; filename=\"big.zip\"", broken); assertTrue("must throw", false) }
            catch (e: ApiException) { assertEquals("The connection was lost while the file was arriving, so it was not kept. Ask for it again.", e.message); assertFalse(e.network) }
            assertNull(cut.file); assertTrue(folder.list()!!.isEmpty())
            // A file the phone cannot write (here: its folder cannot be made) is said as that, not as a lost connection.
            val blocker = File(folder, "blocker").also { it.writeText("x") }
            val full = PageFileSink(File(blocker, "inside")) { true }
            try { full.receive("attachment; filename=\"list.csv\"", "x".byteInputStream()); assertTrue("must throw", false) }
            catch (e: ApiException) { assertEquals("The server sent a file, but it could not be saved on this device to open. Free some space, then ask for it again.", e.message) }
            assertNull(full.file); blocker.delete(); assertTrue(folder.list()!!.isEmpty())
            // A phone with no screen lock keeps no file: refused with the words used for a client's document, and nothing is written.
            val none = PageFileSink(folder) { false }
            try { none.receive("attachment; filename=\"list.csv\"", "x".byteInputStream()); assertTrue("must throw", false) }
            catch (e: ApiException) { assertEquals("This phone has no screen lock, so documents are not saved on it to open. Open it on the website, or set a screen lock in Settings.", e.message) }
            assertNull(none.file); assertTrue(folder.list()!!.isEmpty())
        } finally { folder.deleteRecursively() }
        // The same sentence as a client's document, and the same rules in Api.page: the lock rule before a download is sent,
        // nothing kept when the account changed or no answer came, removed as documents are.
        val api = code("Api.kt")
        assertTrue(api.contains("throw ApiException(\"$NO_LOCK_NO_FILE\")"))
        val pages = api.substring(api.indexOf("suspend fun page("), api.indexOf("suspend fun uploadDocument("))
        assertTrue(pages.contains("if (expectFile && !store.phoneCanKeepClientData) throw ApiException(NO_LOCK_NO_FILE)"))
        assertTrue(pages.contains("PageFileSink(java.io.File(docsFolder, PageRules.FOLDER)) { store.phoneCanKeepClientData }"))
        assertTrue(pages.contains("into.discard()"))
        assertTrue(api.contains("if (token != sessionToken) throw ApiException(\"Your account changed. Please reload this screen.\")"))
        assertTrue(api.contains("java.io.File(docsFolder, PageRules.FOLDER).listFiles { f -> f.name.endsWith(\".tmp\") || docExpired(f.lastModified(), now) }?.forEach { it.delete() }"))
        assertTrue(api.contains("docsFolder.deleteRecursively()"))
        // Sent as an administration action is: once, with the proof's id in its header, and nothing of it queued or kept.
        assertTrue(api.contains("if (action.startsWith(\"admin_\") || action in PageRules.ACTIONS) adminProofId?.let { conn.setRequestProperty(\"X-Admin-Proof\", it) }"))
        assertFalse(pages.contains("cache")); assertFalse(pages.contains("queue")); assertFalse(pages.contains("store.put")); assertFalse(pages.contains("Log."))
        assertFalse(code("CachePolicy.kt").contains("page_")); assertFalse(code("CachePolicy.kt").contains("\"pages\""))
    }

    @Test fun somethingThatIsNotAFileIsNotTakenForOne() {
        // A download was asked and a page came instead: its own error is said, or that no file came.
        assertEquals("That invoice no longer exists.", PageRules.notAFile(JSONObject("""{"ok":true,"messages":[{"text":"That invoice no longer exists.","type":"error"},{"text":"Hello","type":"info"}],"blocks":[]}""")))
        assertEquals("The server did not send a file, so nothing was downloaded.", PageRules.notAFile(JSONObject("""{"ok":true,"blocks":[]}""")))
        val screens = code("ui/PageScreens.kt")
        assertTrue(screens.contains("expectFile = true"))
        assertTrue(screens.contains("f != null -> PageRules.downloaded(f.name) to openDownloaded(context, f.file)"))
        assertTrue(screens.contains("else -> null to PageRules.notAFile(answer.reply)"))
        // A body that is neither JSON nor a file with its header is refused by the app's one rule for unreadable answers.
        assertTrue(code("Api.kt").contains("if (status in 200..299 && json.optBoolean(UNREADABLE)) throw ApiException(UNEXPECTED_REPLY, status, reply = JSONObject())"))
        // Offered exactly as a client's downloaded document is: the same function opens both.
        val docs = code("ui/DocumentsScreen.kt")
        assertTrue(docs.contains("suspend fun openDocument(api: Api, context: android.content.Context, id: Int): String? = openDownloaded(context, api.download(id, api.docsFolder))"))
        val screen = code("ui/AdminScreens.kt")
        assertTrue(screen.contains("openDownloaded(context, file.file)"))
        // A file never replaces the page: it sets the notice, and the page and what was typed stay.
        val came = screen.substring(screen.indexOf("private fun fileCame("), screen.indexOf("private fun readFailed("))
        assertTrue(came.contains("notice = PageRules.downloaded(f.name)")); assertFalse(Regex("\\bpage = ").containsMatchIn(came)); assertFalse(came.contains("entered"))
    }

    /* ---------- Choosing a file to send ---------- */

    @Test fun theDocumentPickerShowsWhatTheFieldAccepts() {
        val csv = PageRules.pickerTypes(form("f3").fields.single().accept)
        assertTrue(csv.containsAll(listOf("text/csv", "text/comma-separated-values", "application/vnd.ms-excel")))
        assertFalse(csv.contains("*/*")); assertFalse(csv.any { it.startsWith("image/") })
        assertEquals(listOf("image/png", "image/jpeg"), PageRules.pickerTypes(listOf("image/png", "image/jpeg")))
        assertEquals(listOf("application/pdf", "image/png"), PageRules.pickerTypes(listOf(".pdf", ".PNG")))
        // Anything, or an ending this app does not know: any file (the server checks it either way).
        assertEquals(listOf("*/*"), PageRules.pickerTypes(emptyList())); assertEquals(listOf("*/*"), PageRules.pickerTypes(listOf(".csv", ".numbers")))
        assertTrue(form("f3").hasFile)
        // Sent in "files" as base64, with its form, as the administration icon is.
        val f = form("f3")
        val body = AdminRules.saveBody(f, f.actions[0], mapOf("csv" to AdminFile("items.csv", byteArrayOf(1, 2, 3))))
        assertEquals("equipment_import", body.getString("page"))
        assertEquals("AQID", body.getJSONObject("files").getJSONObject("csv").getString("data")); assertEquals("items.csv", body.getJSONObject("files").getJSONObject("csv").getString("name"))
        val screen = code("ui/AdminScreens.kt")
        assertTrue(screen.contains("ActivityResultContracts.OpenDocument()")); assertFalse(screen.contains("GetContent"))
        assertTrue(screen.contains("picker.launch(PageRules.pickerTypes(f.accept).toTypedArray())"))
    }

    /* ---------- Where pages are opened from ---------- */

    @Test fun theMoreListHasTheEntryForEveryoneOnAServerThatHasPages() {
        assertEquals("Reports, billing and more", PageRules.MENU_TITLE); assertEquals("Website pages in the app", PageRules.MENU_HINT)
        val more = code("ui/MoreScreen.kt")
        // One row, its hint inside its one label; shown by the server's version alone (no permission: it is for everyone).
        assertTrue(more.contains("if (pagesOffered(api)) ListRow(listOf(org.casemanagement.app.PageRules.MENU_TITLE, org.casemanagement.app.PageRules.MENU_HINT), onClick = { nav.navigate(\"pages\") })"))
        assertTrue(code("ui/PageScreens.kt").contains("fun pagesOffered(api: Api): Boolean = serverAtLeast(api.serverVersion, PageRules.SERVER)"))
        assertTrue(serverAtLeast("4.49.0", PageRules.SERVER)); assertTrue(serverAtLeast("4.50.1", PageRules.SERVER)); assertFalse(serverAtLeast("4.48.2", PageRules.SERVER))
        // Administration is where it was, unchanged.
        assertTrue(more.contains("if (org.casemanagement.app.AdminRules.entryShown(api.permsLoaded, api.perms)) ListRow(listOfNotNull(\"Administration\", \"Settings, users, offices, wording, connections and software update\","))
        // The list: a heading for each group, one stop for each page (title, then summary), the empty sentence.
        val list = code("ui/PageScreens.kt")
        assertTrue(list.contains("if (home.pages.isEmpty()) Text(PageRules.NONE)"))
        assertTrue(list.contains("Heading(group.ifBlank { PageRules.OTHER_GROUP })")); assertEquals("Other", PageRules.OTHER_GROUP)
        assertTrue(list.contains("Show(state, PageRules.LIST_WHAT)")); assertEquals("the list of pages", PageRules.LIST_WHAT)
        assertTrue(list.contains("ListRow(listOfNotNull(p.title, p.summary.takeIf { it.isNotBlank() }), action = \"open it\", onClick = { nav.navigate(pageRoute(p.id)) })"))
        // The page's screen is the administration screen, told its family by the route.
        val root = code("ui/RootScreen.kt")
        assertTrue(root.contains("composable(\"pages\") { PagesHomeScreen(api, nav) }"))
        assertTrue(root.contains("AdminSectionScreen(api, nav, it.arguments?.getString(\"page\").orEmpty(), it.arguments?.getInt(\"k\") ?: 0, org.casemanagement.app.PageFamily.PAGE)"))
        // The renderer is not copied: there is one screen, one model and one set of drawing functions.
        val all = app.walkTopDown().filter { it.extension == "kt" }.joinToString("\n") { it.readText() }
        for (one in listOf("fun AdminSectionScreen(", "class AdminSectionModel", "private fun AdminItems(", "private fun AdminFormView(", "private fun AdminFieldView(", "private fun AdminTable("))
            assertEquals(one, 1, Regex(Regex.escape(one)).findAll(all).count())
        // The one button for the administrator parts, at the top of the page's content.
        val screen = code("ui/AdminScreens.kt")
        assertEquals(1, Regex("PageRules\\.ADMIN_PARTS\\b").findAll(screen).count())
        assertTrue(screen.indexOf("if (p != null && p.adminParts) SecondaryButton(PageRules.ADMIN_PARTS") < screen.indexOf("p != null -> AdminItems(p.blocks, ctx, null)"))
        assertTrue(screen.contains("proved = { np -> noteProof(np); if (!loading) { partsAsked = true; load(api) } }"))
    }

    @Test fun theAppsOwnScreensOfferTheirPagesWithThePagesPermission() {
        assertEquals("Download the client's file (ZIP)", PageRules.CLIENT_ZIP)
        assertEquals("Administrator steps for this record (legal hold, purge)", PageRules.CLIENT_ADMIN_STEPS)
        assertEquals("Payments, write-off, void and memo (Invoices page)", PageRules.INVOICES_PAGE)
        assertEquals("Download the invoice", PageRules.INVOICE_DOWNLOAD)
        assertEquals("Training progress report", PageRules.TRACK_REPORT)
        assertEquals("Download or email the evaluation report", PageRules.EVAL_REPORT)
        assertEquals("Import equipment", PageRules.EQUIPMENT_IMPORT); assertEquals("QR labels", PageRules.EQUIPMENT_LABELS)
        assertEquals("Equipment page (loan from a scanned label, correct a last service date)", PageRules.EQUIPMENT_PAGE)
        val client = code("ui/ClientsScreen.kt")
        // Under the heading "Record keeping", and not for the copy kept on the phone with no signal.
        assertTrue(client.contains("if (savedAt == null && pagesOffered(api) && api.can(\"clients\")) {"))
        assertTrue(client.contains("Heading(org.casemanagement.app.PageRules.CLIENT_RECORDS_HEADING)")); assertEquals("Record keeping", PageRules.CLIENT_RECORDS_HEADING)
        assertTrue(client.contains("PageDownloadButton(api, org.casemanagement.app.PageRules.CLIENT_ZIP, \"client_export\", mapOf(\"id\" to id.toString()), nav)"))
        assertTrue(client.contains("if (org.casemanagement.app.AdminRules.entryShown(api.permsLoaded, api.perms))"))
        assertTrue(client.contains("PageOpenButton(nav, org.casemanagement.app.PageRules.CLIENT_ADMIN_STEPS, \"client\", mapOf(\"id\" to id.toString()), org.casemanagement.app.PageRules.CLIENT_RECORDS_PART)"))
        assertEquals("records-h", PageRules.CLIENT_RECORDS_PART)
        val invoices = code("ui/V438Screens.kt")
        assertTrue(invoices.contains("val pages = pagesOffered(api) && api.can(\"billing\")"))
        assertTrue(invoices.contains("if (pages) PageOpenButton(nav, org.casemanagement.app.PageRules.INVOICES_PAGE, \"invoices\","))
        assertTrue(invoices.contains("downloadPageFile(api, context, \"invoice_pdf\", mapOf(\"invoice\" to invoice.toString()), nav)"))
        assertTrue(invoices.contains("PageDownloadButton(api, org.casemanagement.app.PageRules.INVOICE_DOWNLOAD, \"invoice_pdf\", mapOf(\"invoice\" to id.toString()), nav)"))
        assertEquals("A draft can be marked submitted here. Recording payments and write-offs, voiding and memos are on the Invoices page, which opens in the app.", INVOICE_PAYMENTS_NOTE_PAGES)
        assertTrue(code("ui/TrackScreen.kt").contains("if (pagesOffered(api) && api.can(\"reports\")) PageOpenButton(nav, org.casemanagement.app.PageRules.TRACK_REPORT, \"report\", mapOf(\"track\" to trackId.toString()))"))
        assertTrue(code("ui/V437Screens.kt").contains("if (pagesOffered(api) && api.can(\"reports\")) PageOpenButton(nav, org.casemanagement.app.PageRules.EVAL_REPORT, \"eval_report\", mapOf(\"assessment\" to assessmentId.toString()))"))
        val equipment = code("ui/EquipmentScreen.kt")
        assertTrue(equipment.contains("if (pagesOffered(api) && api.can(\"equipment\")) {"))
        for ((label, page) in listOf("EQUIPMENT_IMPORT" to "equipment_import", "EQUIPMENT_LABELS" to "equipment_labels", "EQUIPMENT_PAGE" to "equipment"))
            assertTrue(page, equipment.contains("PageOpenButton(nav, org.casemanagement.app.PageRules.$label, \"$page\")"))
        // 4.49.1: the label scanner is there (V4491Test): ZXing's core and CameraX, never ML Kit or Google Play services.
        val gradle = File("build.gradle.kts").readText().lowercase()
        for (lib in listOf("mlkit", "play-services", "gms")) assertFalse(lib, gradle.contains(lib))
        assertTrue(equipment.contains("ScanLabelButton(nav)"))
        // A record's link opens the app's own screens; where the person may not, a client as the page and a track on the website.
        val open = code("ui/PageScreens.kt")
        assertTrue(open.contains("nav.navigate(if (api.can(\"clients\")) \"client/\$id\" else pageRoute(\"client\", mapOf(\"id\" to id.toString())))"))
        // A track is found among the person's active tracks, as on the iPhone; one that is not is offered on the website.
        assertTrue(open.contains("suspend fun trackOwner(api: Api, trackId: Int): Int = parseTracks(api.call(\"tracks\")).firstOrNull { it.id == trackId }?.clientId ?: 0"))
        val screen = code("ui/AdminScreens.kt")
        assertTrue(screen.contains("if (owner > 0) nav.navigate(\"track/\$owner/\$id\") else trackNotHere = id"))
        assertTrue(screen.contains("Announce(if (trackAsked != 0) PageRules.TRACK_LOADING else null)"))
        assertTrue(screen.contains("Confirm(PageRules.TRACK_TITLE, PageRules.TRACK_NOT_HERE, PageRules.TRACK_ON_WEBSITE,"))
        assertTrue(screen.contains("openSitePage(api, context, PageRules.trackPath(id))")); assertEquals("track.php?id=12", PageRules.trackPath(12))
        assertEquals("Loading track…", PageRules.TRACK_LOADING); assertEquals("Open the track on the website", PageRules.TRACK_ON_WEBSITE)
        assertEquals("That track is not among your active tracks, so it cannot be opened here. Open it on the website.", PageRules.TRACK_NOT_HERE)
        // The Invoices page opens on the one invoice the screen shows; a list's download names its invoice; a wait is "Please wait…".
        assertTrue(invoices.contains("PageOpenButton(nav, org.casemanagement.app.PageRules.INVOICES_PAGE, \"invoices\", if (single > 0) mapOf(\"id\" to single.toString()) else emptyMap())"))
        assertEquals("Download the invoice INV-0042", PageRules.invoiceDownload("INV-0042")); assertEquals("Download the invoice", PageRules.invoiceDownload(""))
        assertEquals("Please wait…", PageRules.DOWNLOADING); assertEquals("Another page is still being opened. Wait for it.", PageRules.ANOTHER_OPENING)
        // A screen opened for one part of a page shows only that part, also when a save drew the page whole.
        val whole = parseAdminPage(JSONObject("""{"ok":true,"section":"client","title":"Jordan Example","blocks":[
            {"type":"heading","level":2,"text":"Notes","anchor":"notes-h"},{"type":"text","text":"A note."},
            {"type":"heading","level":2,"text":"Record keeping","anchor":"records-h"},{"type":"text","text":"Legal hold: off."},
            {"type":"heading","level":3,"text":"Purge","anchor":"purge-h"},{"type":"text","text":"Nothing is due."},
            {"type":"heading","level":2,"text":"Documents","anchor":"docs-h"},{"type":"text","text":"None."}]}"""), family = PageFamily.PAGE)
        val part = whole.onlyPart("records-h")
        assertEquals(4, part.blocks.size); assertEquals(AdminItem.Heading(2, "Record keeping", "records-h"), part.blocks[0]); assertEquals(AdminItem.Text("Nothing is due."), part.blocks[3])
        assertEquals(PageFamily.PAGE, part.family); assertEquals("Jordan Example", part.title)
        assertEquals(8, whole.onlyPart(null).blocks.size); assertEquals(8, whole.onlyPart("absent-h").blocks.size)
        assertEquals(2, whole.onlyPart("docs-h").blocks.size)
        assertTrue(screen.contains("page = if (t.family == PageFamily.PAGE) p.onlyPart(t.part) else p"))
        assertTrue(screen.contains("page = if (family == PageFamily.PAGE) shown.onlyPart(part) else shown"))
    }

    /* ---------- Long tables ---------- */

    @Test fun aLongTablesRowsAreBuiltAHundredAtATime() {
        assertEquals(100, PageRules.TABLE_ROWS)
        assertEquals("Show the next 100 rows (1400 left)", PageRules.moreRows(1400))
        assertEquals("Show the last 100 rows", PageRules.moreRows(100)); assertEquals("Show the last 37 rows", PageRules.moreRows(37)); assertEquals("Show the last row", PageRules.moreRows(1))
        val screen = code("ui/AdminScreens.kt")
        val table = screen.substring(screen.indexOf("private fun AdminTable("), screen.indexOf("private fun AdminFormView("))
        assertTrue(table.contains("var built by remember(t) { mutableIntStateOf(PageRules.TABLE_ROWS) }"))
        assertTrue(table.contains("t.rows.take(built).forEachIndexed { i, row ->"))
        // Each row is one stop (its title, then "label: text" for each value), and the first of the rows just built takes focus.
        assertTrue(table.contains("if (row.lines.isNotEmpty()) ListRow(row.lines, modifier = if (i == moveTo)"))
        assertTrue(table.contains("if (t.rows.size > built) SecondaryButton(PageRules.moreRows(t.rows.size - built)) { moveTo = built; built += PageRules.TABLE_ROWS }"))
        assertEquals(listOf("INV-0007", "Client: Jordan Example", "Status: Draft"), (parsed().blocks.first { it is AdminItem.Table } as AdminItem.Table).rows.single().lines)
    }

    /* ---------- Parity follow-ups ---------- */

    @Test fun theAppsOwnMicrophoneSentencesStayOutOfATranscript() {
        // Every name the app itself gives a microphone is in the list, in both sentences.
        for (kind in MicRules.Kind.values()) assertTrue(kind.name, MicRules.name(MicRules.Mic(1, kind)) in MicRules.OWN_NAMES)
        assertTrue(RecordingRules.OWN_PHRASES.containsAll(listOf("Now recording from Phone microphone.", "Microphone: Phone microphone.", "Now recording from Bluetooth headset.", "Microphone: Wired headset microphone.")))
        fun clean(t: String) = RecordingRules.removingOwnPhrases(t, emptyList())
        assertEquals("We began. Then we went on.", clean("We began. Now recording from Wired headset microphone. Then we went on."))
        assertEquals("We began then we went on", clean("We began now recording from phone microphone then we went on"))
        assertEquals("Everyone agreed.", clean("Microphone: USB microphone. Everyone agreed."))
        // The consent line that names a headset: the app's words around the name go, with the name.
        assertEquals("Everyone agreed.", clean("Microphone: Phone microphone. The phone's own microphone is used so the sound in Sam's Earbuds Pro stays at full quality. Everyone agreed."))
        // A headset's own name: taken out when the app said it in this run (kept in memory only).
        assertEquals("We began. Now recording from Sam's Earbuds. Then we went on.", clean("We began. Now recording from Sam's Earbuds. Then we went on."))
        assertEquals("We began. Then we went on.", RecordingRules.removingOwnPhrases("We began. Now recording from Sam's Earbuds. Then we went on.", listOf("Sam's Earbuds")))
        MicRules.noteSaid(" Desk Mic 2 "); assertTrue("Desk Mic 2" in MicRules.saidNames())
        assertEquals("We began. Then we went on.", RecordingRules.removingOwnPhrases("We began. now recording from desk mic 2 Then we went on."))
        assertTrue(code("RecordingService.kt").contains("MicRules.noteSaid(name)"))
        // What people say is left alone.
        assertEquals("The phone's own microphone is used so the sound is better.", clean("The phone's own microphone is used so the sound is better."))
        assertEquals("They asked which microphone to buy.", clean("They asked which microphone to buy."))
    }

    @Test fun checkInStaysHiddenForASessionWithAKeptCompletion() {
        // Kept on Android (the safer rule), for the iPhone to match: a session whose completion waits to be sent offers no Check in.
        assertTrue("check_in" in QUEUED_OUTCOME_HIDES)
    }

    @Test fun tickedBoxesOfAGetFormTravelAsOneText() {
        // Custom reports' "Columns": a group of ticked boxes in a form that is a read. A query is text by name, so the
        // chosen values go as one text, each followed by U+001F (so one box alone is still a list); the server splits it and sends it back so.
        assertEquals("\u001F", AdminRules.LIST_SEPARATOR); assertEquals(1, AdminRules.LIST_SEPARATOR.length); assertEquals(0x1F, AdminRules.LIST_SEPARATOR[0].code)
        val f = parseAdminForm(JSONObject("""{"type":"form","id":"f1","section":"custom_reports","method":"get","query":{"report":"clients"},"hidden":{},
            "fields":[{"type":"choice","id":"cols","name":"cols","label":"Columns","required":false,"multiple":true,
              "options":[{"value":"name","label":"Name"},{"value":"status","label":"Status"},{"value":"county","label":"County"}],"value":["name"]},
             {"type":"text","id":"q","name":"q","label":"Search","required":false,"value":""}],
            "actions":[{"label":"Show the report","name":null,"value":"","style":"primary"}]}"""), PageFamily.PAGE)
        assertTrue(f.isFilter); assertTrue(f.fields[0].multiple); assertEquals(listOf("name"), f.fields[0].values)
        // What was ticked, in the order chosen.
        assertEquals(mapOf("report" to "clients", "cols" to "name\u001Fstatus\u001F", "q" to ""), AdminRules.filterQuery(f, f.actions[0], mapOf("cols" to listOf("name", "status"))))
        // One box alone still ends with the separator: without it the server would take it for plain text and lose the choice.
        assertEquals("county\u001F", AdminRules.filterQuery(f, f.actions[0], mapOf("cols" to listOf("county")))["cols"])
        // Nothing touched: the boxes as the server drew them.
        assertEquals("name\u001F", AdminRules.filterQuery(f, f.actions[0], emptyMap())["cols"])
        // Nothing chosen: the name is left out.
        assertFalse(AdminRules.filterQuery(f, f.actions[0], mapOf("cols" to emptyList<String>())).containsKey("cols"))
        // The page read again comes with the joined text in its query (the form's "query") and the list as the field's value:
        // the choice is kept, a changed choice replaces it, and unticking everything takes the name out of the query.
        val again = parseAdminForm(JSONObject("""{"type":"form","id":"f1","section":"custom_reports","method":"get","query":{"report":"clients","cols":"name\u001Fstatus\u001F"},"hidden":{},
            "fields":[{"type":"choice","id":"cols","name":"cols","label":"Columns","required":false,"multiple":true,
              "options":[{"value":"name","label":"Name"},{"value":"status","label":"Status"}],"value":["name","status"]}],"actions":[{"label":"Show the report","style":"primary"}]}"""), PageFamily.PAGE)
        assertEquals(listOf("name", "status"), again.fields[0].values)
        assertEquals(mapOf("report" to "clients", "cols" to "name\u001Fstatus\u001F"), AdminRules.filterQuery(again, again.actions[0], emptyMap()))
        assertEquals(mapOf("report" to "clients", "cols" to "status\u001F"), AdminRules.filterQuery(again, again.actions[0], mapOf("cols" to listOf("status"))))
        assertEquals(mapOf("report" to "clients"), AdminRules.filterQuery(again, again.actions[0], mapOf("cols" to emptyList<String>())))
        // It is sent as one text in the read's query, and a saved form still sends a list as a list.
        val read = AdminRules.readBody(PageTarget(PageFamily.PAGE, "custom_reports", mapOf("cols" to "name\u001Fstatus\u001F")))
        assertEquals("name\u001Fstatus\u001F", read.getJSONObject("query").getString("cols"))
        assertTrue(read.toString().contains("name\\u001fstatus\\u001f", ignoreCase = true))
        val post = parseAdminForm(JSONObject("""{"id":"f2","section":"custom_reports","method":"post","fields":[{"type":"choice","id":"cols","name":"cols","label":"Columns","multiple":true,
            "options":[{"value":"name","label":"Name"},{"value":"status","label":"Status"}],"value":[]}],"actions":[{"label":"Save","name":"save","value":"1"}]}"""), PageFamily.PAGE)
        assertEquals("""["name","status"]""", AdminRules.post(post, post.actions[0], mapOf("cols" to listOf("name", "status"))).getJSONArray("cols").toString())
    }

    @Test fun aPageThatComesInsteadOfAFileIsOpenedAsAPage() {
        // The client's ZIP for an administrator who has not just proved who they are: a described page, not the file.
        val reply = JSONObject("""{"ok":true,"section":"client_export","query":{"id":"12"},"title":"Client file (ZIP)","messages":[],
            "blocks":[{"type":"text","text":"Confirm it is you to download this client's file."}],"as_admin":false,"admin_parts":true,
            "proof":{"proved":false,"seconds_left":0,"lasts_minutes":10,"code_kind":"email","code_waiting":false,"code_seconds_left":0,"microsoft":false}}""")
        val page = PageRules.pageInsteadOfFile(reply, "client_export", mapOf("id" to "12"))
        assertNotNull(page); page!!
        assertEquals("client_export", page.section); assertEquals(mapOf("id" to "12"), page.query); assertEquals("Client file (ZIP)", page.title)
        assertEquals(PageFamily.PAGE, page.family); assertFalse(page.asAdmin); assertTrue(page.adminParts); assertEquals(1, page.blocks.size)
        // An answer that names no place of its own opens where the file was asked for, with the same query.
        val bare = PageRules.pageInsteadOfFile(JSONObject("""{"ok":true,"title":"T","blocks":[{"type":"text","text":"x"}]}"""), "client_export", mapOf("id" to "12"))!!
        assertEquals("client_export", bare.section); assertEquals(mapOf("id" to "12"), bare.query)
        // Neither a file nor a described page: nothing opens, and the sentence says nothing was downloaded (or the answer's own error).
        assertNull(PageRules.pageInsteadOfFile(JSONObject("""{"ok":true}"""), "client_export", emptyMap()))
        assertNull(PageRules.pageInsteadOfFile(JSONObject("""{"ok":false,"error":"No.","blocks":[]}"""), "client_export", emptyMap()))
        assertNull(PageRules.pageInsteadOfFile(JSONObject("{}"), "invoice_pdf", emptyMap()))
        assertEquals("The server did not send a file, so nothing was downloaded.", PageRules.notAFile(JSONObject("""{"ok":true}""")))
        // The entry point: the file is offered; a page is opened as a page, handed what was read (never read twice), with nothing said; else the sentence.
        val entry = code("ui/PageScreens.kt").substringAfter("suspend fun downloadPageFile").substringBefore("fun PageDownloadButton")
        assertTrue(entry.contains("val instead = if (f == null && nav != null) PageRules.pageInsteadOfFile(answer.reply, page, query) else null"))
        assertTrue(entry.contains("instead != null && nav != null -> { nav.navigate(AdminNav.route(instead.section, instead.query, family = PageFamily.PAGE, page = instead)); null to null }"))
        assertTrue(entry.indexOf("f != null ->") < entry.indexOf("instead != null && nav != null ->")); assertTrue(entry.indexOf("instead != null && nav != null ->") < entry.indexOf("else -> null to PageRules.notAFile(answer.reply)"))
        // Every download entry point hands over the way to open a page.
        assertTrue(code("ui/RootScreen.kt").contains("InvoiceDocumentScreen(api, n0(it, \"id\"), nav)"))
        val all = app.walkTopDown().filter { it.extension == "kt" }.joinToString("\n") { it.readText() }
        assertEquals(0, Regex("PageDownloadButton\\(api, [^\\n]*toString\\(\\)\\)\\)").findAll(all).count())
        // After the proof the page is read again and IS the file: the sentence that asked for the proof gives way to the
        // screen of a page that was only a file ("Downloaded NAME." said once, "Download it again: NAME").
        assertTrue(PageRules.fileReplacesPage(true, page))
        assertFalse(PageRules.fileReplacesPage(false, page)); assertFalse(PageRules.fileReplacesPage(true, null))
        // A page with a form keeps what was typed in it; a page drawn as an administrator already is not replaced either.
        val withForm = parseAdminPage(JSONObject("""{"ok":true,"section":"credentials","title":"T","admin_parts":true,"blocks":[{"type":"form","id":"f1","section":"credentials","method":"post",
            "fields":[{"type":"text","id":"n","name":"n","label":"N"}],"actions":[{"label":"Save","name":"s","value":"1"}]}]}"""), family = PageFamily.PAGE)
        assertFalse(PageRules.fileReplacesPage(true, withForm))
        assertFalse(PageRules.fileReplacesPage(true, parseAdminPage(JSONObject("""{"ok":true,"section":"x","title":"T","as_admin":true,"blocks":[{"type":"text","text":"x"}]}"""), family = PageFamily.PAGE)))
        val screen = code("ui/AdminScreens.kt")
        assertTrue(screen.contains("if (PageRules.fileReplacesPage(partsAsked, page)) page = null"))
        assertTrue(screen.indexOf("if (PageRules.fileReplacesPage(partsAsked, page)) page = null") < screen.indexOf("fileCame(file)"))
        assertTrue(screen.contains("if (page == null) onlyFile = f.name")); assertTrue(screen.contains("notice = PageRules.downloaded(f.name)"))
    }
}
