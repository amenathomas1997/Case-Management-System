package org.casemanagement.app

import org.casemanagement.app.ui.atProfitabilityShown
import org.casemanagement.app.ui.serverChangeWarning
import org.casemanagement.app.ui.serverChangeYes
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import java.io.File

/** 4.45.0: Administration in the app (the generic section screen, the proof of identity, Software update). */
class V445AdminTest {
    private val app = File("src/main/java/org/casemanagement/app")
    private fun source(name: String) = File(app, name).readText()
    private val adminFiles = listOf("AdminModel.kt", "ui/AdminScreens.kt", "ui/AdminUpdateScreen.kt")

    private val proofOff = """{"proved":false,"seconds_left":0,"lasts_minutes":10,"code_kind":"authenticator","code_waiting":false,"code_seconds_left":0,"microsoft":false}"""

    /** A section in the contract's shapes, with made-up names. */
    private val page = """{"ok":true,"section":"settings","query":{},"title":"Settings","messages":[{"text":"Read from the server.","type":"info"}],
      "blocks":[
        {"type":"heading","level":2,"text":"Time zone","anchor":"time-h"},
        {"type":"text","text":"Each value here replaces the one in the server's file."},
        {"type":"link","label":"Open System health","section":"system_health","query":{}},
        {"type":"link","label":"Manage user Avery Madeup","section":"users","query":{"id":"1"}},
        {"type":"link","label":"My Account","url":"https://example.invalid/account.php","external":true},
        {"type":"table","caption":"All user accounts","columns":["Name","Email"],
         "rows":[{"title":"Avery Madeup","values":[{"label":"Email","text":"avery@example.invalid"},{"label":"","text":"Active"}],
           "links":[{"label":"Edit Avery Madeup","section":"users","query":{"id":"1"}}],
           "forms":[{"type":"form","id":"f2","section":"users","method":"post","query":{},"hidden":{"csrf":"t","user_id":"1"},"fields":[],
             "actions":[{"label":"Sign Avery Madeup out of all phones","name":"signout","value":"1","style":"danger","confirm":"Avery Madeup is signed out of every phone.","proof":true}]}]}]},
        {"type":"form","id":"f1","section":"settings","method":"post","query":{"tab":"mail"},"hidden":{"csrf":"t","act":"save","ids":["1","2"]},
         "fields":[
           {"type":"heading","level":3,"text":"Mail"},
           {"type":"note","text":"Used for every email."},
           {"type":"text","id":"org","name":"org_name","label":"Organisation name","help":"Shown on letters","required":true,"value":"Invented Agency","limits":{"max_length":80}},
           {"type":"multiline","id":"sig","name":"signature","label":"Signature","value":"Line one"},
           {"type":"number","id":"mins","name":"idle","label":"Minutes","value":"30","limits":{"min":"5","max":"120","step":"1"}},
           {"type":"toggle","id":"on","name":"feat[draft]","label":"Drafts","value":true,"on_value":"yes"},
           {"type":"toggle","id":"off","name":"feat[x]","label":"Extra","value":false},
           {"type":"choice","id":"zone","name":"tz","label":"Time zone","value":"b","options":[{"value":"a","label":"East","group":"North"},{"value":"b","label":"West"},{"value":"c","label":"Old","disabled":true}]},
           {"type":"choice","id":"days","name":"days","label":"Days","multiple":true,"value":["mon"],"options":[{"value":"mon","label":"Monday"},{"value":"tue","label":"Tuesday"}]},
           {"type":"date","id":"from","name":"from","label":"From","value":"2026-12-08"},
           {"type":"time","id":"at","name":"at","label":"At","value":"09:30"},
           {"type":"colour","id":"col","name":"colour","label":"Colour","value":"#112233"},
           {"type":"secret","id":"key","name":"api_key","label":"Key","stored":true},
           {"type":"secret","id":"key2","name":"api_key2","label":"Second key","stored":false},
           {"type":"file","id":"icon","name":"icon","label":"Icon","accept":["image/png"]},
           {"type":"text","id":"ro","name":"code","label":"Code","value":"AB1","read_only":true,"send":true},
           {"type":"text","id":"dis","name":"gone","label":"Gone","value":"x","read_only":true,"send":false},
           {"type":"choice","id":"mode","name":"mode","label":"Mode","multiple":false,"value":"b","options":[{"value":"a","label":"First"},{"value":"b","label":"Second"}]}
         ],
         "actions":[{"label":"Save mail settings","name":"save","value":"1","style":"primary"},
                    {"label":"Download the app kit","name":null,"style":"secondary","website_only":true,"reason":"A zip file for a computer.","url":"https://example.invalid/phone_apps.php"}]},
        {"type":"form","id":"f3","section":"users","method":"get","query":{},"hidden":{},
         "fields":[{"type":"text","id":"q","name":"q","label":"Search","value":""}],"actions":[{"label":"Search users","name":null,"style":"secondary"}]}
      ],"proof":$proofOff}"""

    private fun parsed() = parseAdminPage(JSONObject(page))
    private fun form(id: String) = parsed().forms.first { it.id == id }

    /* ---------- Who sees it ---------- */

    @Test fun theEntryNeedsTheAdministrationPermission() {
        assertTrue(AdminRules.entryShown(true, listOf("clients", "admin")))
        assertFalse(AdminRules.entryShown(true, listOf("clients", "billing")))
        // Before `me` has answered nothing is assumed.
        assertFalse(AdminRules.entryShown(false, listOf("admin")))
        assertTrue(source("ui/MoreScreen.kt").contains("AdminRules.entryShown(api.permsLoaded, api.perms)) ListRow(listOfNotNull(\"Administration\""))
        assertTrue(source("ui/AdminScreens.kt").contains("if (!AdminRules.entryShown(api.permsLoaded, api.perms))"))
    }

    @Test fun sectionsAreListedAsTheServerSendsThem() {
        val home = parseAdminSections(JSONObject("""{"ok":true,"sections":[
            {"id":"admin","title":"Administration","summary":"Add a team member","group":"People and organisation"},
            {"id":"settings","title":"Settings","summary":"","group":"System"},
            {"id":"users","title":"User management","summary":"Edit an account","group":"People and organisation"},
            {"id":"later","title":"A later section","summary":"","group":"New group"}],
          "website_only":[{"title":"Installer","reason":"Set up on the website."},{"title":"Connect QuickBooks","reason":"Sign in to Intuit.","url":"https://example.invalid/qbo.php"}],
          "proof":$proofOff}"""))
        assertEquals(listOf("People and organisation", "System", "New group"), home.groups.map { it.first })
        assertEquals(listOf("admin", "users"), home.groups[0].second.map { it.id })
        assertNull(home.websiteOnly[0].url)
        assertEquals("https://example.invalid/qbo.php", home.websiteOnly[1].url)
        assertEquals(false, home.proof?.proved)
    }

    /* ---------- The blocks ---------- */

    @Test fun everyBlockTypeIsRead() {
        val p = parsed()
        assertEquals("Settings", p.title)
        assertEquals("info", p.messages.single().type)
        assertEquals(setOf("time-h"), p.anchors)
        val kinds = p.blocks.map { it::class.simpleName }
        assertEquals(listOf("Heading", "Text", "Link", "Link", "Link", "Table", "Form", "Form"), kinds)
        val links = p.blocks.filterIsInstance<AdminItem.Link>().map { it.link }
        assertEquals("system_health", links[0].section)
        assertEquals(mapOf("id" to "1"), links[1].query)
        assertNull(links[2].section); assertTrue(links[2].external)
        val table = p.blocks.filterIsInstance<AdminItem.Table>().single()
        // A row is one stop: its title, then each value with its column.
        assertEquals(listOf("Avery Madeup", "Email: avery@example.invalid", "Active"), table.rows[0].lines)
        assertEquals("Edit Avery Madeup", table.rows[0].links.single().label)
        val rowAction = table.rows[0].forms.single().actions.single()
        assertTrue(rowAction.danger && rowAction.proof)
        assertEquals("Sign Avery Madeup out of all phones?", AdminRules.confirmTitle(rowAction))
        // Forms in rows are found too.
        assertEquals(listOf("f2", "f1", "f3"), p.forms.map { it.id })
    }

    @Test fun everyFieldTypeIsRead() {
        val f = form("f1")
        assertEquals(listOf("text", "multiline", "number", "toggle", "toggle", "choice", "choice", "date", "time", "colour", "secret", "secret", "file", "text", "text", "choice"), f.fields.map { it.type })
        assertEquals(listOf("Heading", "Text"), f.items.take(2).map { it::class.simpleName })
        val by = f.fields.associateBy { it.id }
        assertTrue(by.getValue("org").required); assertEquals(80, by.getValue("org").maxLength)
        assertEquals("5", by.getValue("mins").min)
        assertEquals("yes", by.getValue("on").onValue); assertEquals("1", by.getValue("off").onValue)
        assertEquals("North: East", by.getValue("zone").options[0].shown); assertEquals("West", by.getValue("zone").options[1].shown)
        assertEquals(listOf("mon"), by.getValue("days").values)
        assertEquals(true, by.getValue("key").stored); assertEquals(false, by.getValue("key2").stored)
        assertTrue(by.getValue("on").checked); assertFalse(by.getValue("off").checked)
        // Every read-only field says whether it goes back: a read-only box does, a disabled one does not.
        assertTrue(by.getValue("ro").readOnly && by.getValue("ro").sent); assertTrue(by.getValue("dis").readOnly); assertFalse(by.getValue("dis").sent)
        // A radio group is one choice whose id is its name.
        assertEquals("mode", by.getValue("mode").name)
        assertTrue(f.hasFile || by.getValue("icon").isFile)
        // The help is part of the label's hint, with no stop of its own.
        assertTrue(AdminRules.hint(by.getValue("org")).orEmpty().contains("Shown on letters"))
        val web = f.actions[1]
        assertTrue(web.websiteOnly); assertNull(web.name); assertEquals("Download the app kit (on the website)", AdminRules.websiteLabel(web.label))
        assertTrue(form("f3").isFilter)
    }

    @Test fun anUnknownBlockOrFieldTypeDoesNotBreakTheSection() {
        val p = parseAdminPage(JSONObject("""{"ok":true,"section":"later","title":"Later","blocks":[
            {"type":"hologram","text":"?"},{"type":"text","text":"Still here."},
            {"type":"form","id":"f","section":"later","method":"post","hidden":{},"fields":[{"type":"slider","id":"s","name":"s","label":"Level","value":"3"}],"actions":[{"label":"Save level","name":"go","value":"1"}]}]}"""))
        assertTrue(p.blocks.any { it is AdminItem.Text })
        // A field type a later server adds is typed as text, so its value still goes back.
        assertEquals("text", p.forms.single().fields.single().type)
        assertEquals("3", AdminRules.post(p.forms.single(), p.forms.single().actions.single(), emptyMap()).getString("s"))
    }

    /* ---------- What is sent ---------- */

    @Test fun aFormIsPostedAsABrowserWould() {
        val f = form("f1")
        val entered = mapOf<String, Any>("org" to "Madeup Agency", "off" to true, "on" to false, "days" to listOf("mon", "tue"), "zone" to "a")
        val body = AdminRules.saveBody(f, f.actions[0], entered)
        assertEquals("settings", body.getString("section"))
        assertEquals("mail", body.getJSONObject("query").getString("tab"))
        val post = body.getJSONObject("post")
        assertEquals("t", post.getString("csrf"))
        assertEquals(2, post.getJSONArray("ids").length())
        assertEquals("Madeup Agency", post.getString("org_name"))
        // Unchanged fields go too.
        assertEquals("Line one", post.getString("signature")); assertEquals("30", post.getString("idle")); assertEquals("#112233", post.getString("colour"))
        assertEquals("2026-12-08", post.getString("from")); assertEquals("09:30", post.getString("at"))
        // A toggle that is off is left out; one that is on sends its own value, under its name as given.
        assertFalse(post.has("feat[draft]")); assertEquals("1", post.getString("feat[x]"))
        assertEquals("a", post.getString("tz"))
        assertEquals(2, post.getJSONArray("days").length())
        assertEquals("1", post.getString("save"))
        // A read-only box goes back as it came, even if something claims to have changed it; one marked "send: false" is left out.
        assertEquals("AB1", AdminRules.post(f, f.actions[0], entered + ("ro" to "changed")).getString("code"))
        assertFalse(post.has("gone")); assertFalse(post.has("icon")); assertFalse(body.has("files"))
        assertEquals("b", post.getString("mode"))
    }

    @Test fun aSecretIsSentOnlyWhenTyped() {
        val f = form("f1")
        val untouched = AdminRules.post(f, f.actions[0], emptyMap())
        assertFalse(untouched.has("api_key")); assertFalse(untouched.has("api_key2"))
        // Typed then emptied again: still not sent, so the stored value stays.
        assertFalse(AdminRules.post(f, f.actions[0], mapOf("key" to "")).has("api_key"))
        assertEquals("new-value", AdminRules.post(f, f.actions[0], mapOf("key" to "new-value")).getString("api_key"))
        assertEquals("A value is stored. Leave empty to keep it", AdminRules.secretNote(true))
        assertEquals("Nothing stored", AdminRules.secretNote(false))
        assertNull(AdminRules.secretNote(null))
        // It starts empty whatever the server sent, and is gone once the save returns.
        val screen = source("ui/AdminScreens.kt")
        assertTrue(screen.contains("\"secret\" -> Field(f.label, entered[f.id] as? String ?: \"\""))
        assertEquals(setOf("org"), AdminRules.withoutSecrets(f.fields, mapOf("org" to "x", "key" to "s", "icon" to AdminFile("a.png", ByteArray(1)))).keys)
        // A filter never carries a secret into a query.
        assertFalse(AdminRules.filterQuery(f, null, mapOf("key" to "s")).containsKey("api_key"))
    }

    @Test fun aFileGoesWithItsFormOnce() {
        val f = form("f1")
        val body = AdminRules.saveBody(f, f.actions[0], mapOf("icon" to AdminFile("icon.png", byteArrayOf(1, 2, 3))))
        val file = body.getJSONObject("files").getJSONObject("icon")
        assertEquals("icon.png", file.getString("name")); assertEquals("AQID", file.getString("data"))
    }

    @Test fun aFilterReadsTheSectionAgainWithItsValues() {
        val f = form("f3")
        assertEquals(mapOf("q" to "avery"), AdminRules.filterQuery(f, f.actions[0], mapOf("q" to "avery")))
    }

    /* ---------- Nothing kept ---------- */

    @Test fun administrationIsNeverStoredLoggedCopiedOrDrafted() {
        for (name in adminFiles) {
            val s = source(name)
            for (banned in listOf("rememberSaveable", "rememberDraft", "DraftStore", "SecureStore", "api.store", "SharedPreferences", "Log.", "println(", "ClipboardManager", "LocalClipboardManager",
                "setPrimaryClip", "SavedStateHandle", "Bundle", "cachedCall", "java.io.File", "openFileOutput", "FileOutputStream")) {
                assertFalse("$name must not use $banned", s.contains(banned))
            }
        }
        // The one thing kept is the step, version and time of an install this phone started.
        val api = source("Api.kt")
        val admin = api.substring(api.indexOf("suspend fun admin("), api.indexOf("var adminUpdateStarted"))
        assertTrue(admin.contains("val reply = try { send(action, query, body, waitMs) }"))
        assertFalse(admin.contains("store.")); assertFalse(admin.contains("cache"))
        assertEquals(setOf("step", "version", "at", "owner"), JSONObject(UpdateStarted("install", "9.9.9", 5L, 7).toJson()).keys().asSequence().toSet())
        // No administration answer is in the offline copies, and the app has no request log.
        assertFalse(source("CachePolicy.kt").contains("admin_"))
        // (Its one log line is a failed background task's exception, with no request in it.)
        assertTrue(api.lines().filter { it.contains("Log.") }.all { it.contains("Background work failed") })
        // Dropped while the app is locked, read again after.
        assertTrue(source("ui/AdminScreens.kt").contains("if (locked) m.lock()"))
        assertTrue(source("ui/AdminUpdateScreen.kt").contains("if (locked) m.lock()"))
    }

    @Test fun theProofPasswordIsTypedEachTimeAndKeptNowhere() {
        val s = source("ui/AdminScreens.kt")
        val dialog = s.substring(s.indexOf("fun AdminProofDialog("), s.indexOf("/* ---------- The list of sections"))
        assertTrue(dialog.contains("var password by remember { mutableStateOf(\"\") }"))
        // Emptied before its one request goes, and when the app locks.
        assertTrue(dialog.contains("val typed = password\n                password = \"\"\n                s.sendPassword(api, typed)"))
        assertTrue(dialog.contains("if (locked) { password = \"\"; code = \"\"; s.wasLocked = true }"))
        // The state that outlives the dialog holds no password and no code.
        val state = s.substring(s.indexOf("class AdminProofState"), s.indexOf("fun AdminProofDialog("))
        assertFalse(Regex("va[lr] (password|code)\\b").containsMatchIn(state))
        // Password and code go in separate requests, each sent once.
        assertTrue(state.contains("api.admin(\"admin_proof\", body = AdminRules.passwordBody(password, resend))"))
        assertFalse(AdminRules.passwordBody("x", false).has("code"))
        assertTrue(state.contains("JSONObject().put(\"code\", code))"))
        // A Microsoft proof never signs anyone in and its verifier is not in saved state.
        val ms = source("MicrosoftSignIn.kt")
        assertTrue(ms.contains("if (p != null && p.proof) { proofAnswer = code to p.verifier; return }"))
        assertTrue(ms.contains("pending?.takeIf { !it.proof }?.let { out.putStringArray(SAVED_KEY"))
    }

    @Test fun theProofIdIsHeldInMemoryOnlyAndDroppedWithTheLock() {
        val api = source("Api.kt")
        // One private field, not saved state and not in the store; told by admin_proof, sent in a header on administration requests only.
        assertTrue(api.contains("@Volatile private var adminProofId: String? = null"))
        assertTrue(api.lines().none { it.contains("adminProofId") && (it.contains("store.") || it.contains("mutableStateOf") || it.contains("Saveable")) })
        // 4.49.0: and on the requests of a website page in the app (pages, page_read, page_save), whose administrator powers need the same proof.
        assertTrue(api.contains("if (action.startsWith(\"admin_\") || action in PageRules.ACTIONS) adminProofId?.let { conn.setRequestProperty(\"X-Admin-Proof\", it) }"))
        assertEquals(1, Regex("setRequestProperty\\(\"X-Admin-Proof\"").findAll(api).count())
        // Only the answer that says "proved" brings it; a password step brings none and ends the one before.
        assertTrue(api.contains("if (action == \"admin_proof\") adminProofId = reply.optString(\"proof_id\").takeIf { reply.optBoolean(\"proved\") && AdminRules.isProofId(it) }"))
        // Dropped on sign-out and with the account, when the session ends, and when the app locks.
        assertEquals(4, Regex("adminProofId = null").findAll(api).count())
        assertTrue(source("ui/RootScreen.kt").contains("LaunchedEffect(hidden) { if (hidden) api.dropAdminProof() }"))
        // A step that used the proof up (its answer says nothing is proved) drops it too.
        assertTrue(api.contains("if (reply.optBoolean(\"proof_required\") || (p != null && !p.optBoolean(\"proved\"))) adminProofId = null"))
        // The screens never see it.
        for (name in adminFiles) assertFalse(source(name).contains("proof_id"))
        assertTrue(AdminRules.isProofId("ab".repeat(32)))
        assertFalse(AdminRules.isProofId("AB".repeat(32))); assertFalse(AdminRules.isProofId("ab".repeat(31))); assertFalse(AdminRules.isProofId(null))
    }

    /* ---------- The proof of identity ---------- */

    @Test fun proofRequiredKeepsWhatWasTypedAndSendsItOnceMore() {
        val f = form("f1")
        val entered = mapOf<String, Any>("org" to "Typed Before The Proof", "key" to "typed-secret")
        val pending = PendingSave(f, f.actions[0], AdminRules.saveBody(f, f.actions[0], entered))
        val refused = AdminRules.outcome(JSONObject("""{"ok":false,"proof_required":true,"error":"Confirm it is you first.","proof":$proofOff}"""), 403, false, "Confirm it is you first.", "settings", emptyMap())
        assertTrue(refused is SaveOutcome.NeedsProof)
        val again = pending.takeForRetry()
        assertNotNull(again)
        assertEquals("Typed Before The Proof", again!!.getJSONObject("post").getString("org_name"))
        assertEquals("typed-secret", again.getJSONObject("post").getString("api_key"))
        // Once only: a second proof_required is shown, not looped.
        assertNull(pending.takeForRetry()); assertTrue(pending.retried)
        // The server's sentence is shown as it is, then that nothing typed is lost.
        val server = "Confirm it is you first: this change needs your password and a code again. Nothing was changed."
        assertEquals("$server ${AdminRules.PROOF_KEEPS}", AdminRules.proofWhy(server, parseAdminProof(JSONObject(proofOff))))
        assertTrue(AdminRules.proofWhy(null, null).contains("What you typed is kept"))
    }

    @Test fun comingBackToTheCodeDoesNotAskForThePasswordAgain() {
        val waiting = parseAdminProof(JSONObject("""{"proved":false,"seconds_left":0,"lasts_minutes":10,"code_kind":"email","code_waiting":true,"code_seconds_left":290,"microsoft":false}"""))!!
        assertEquals(290, waiting.codeSecondsLeft)
        assertEquals("code", AdminRules.proofStep(waiting))
        assertEquals("Your password was already confirmed. Enter the 6-digit code from the email sent to you: there are about 5 minutes left to enter it.", AdminRules.codeWaitingNotice(waiting))
        assertTrue(AdminRules.codeWaitingNotice(waiting.copy(codeKind = "authenticator", codeSecondsLeft = 40)).contains("from your authenticator app: there is about 1 minute left"))
        // Nothing awaited (or nothing known): the password.
        assertEquals("password", AdminRules.proofStep(parseAdminProof(JSONObject(proofOff)))); assertEquals("password", AdminRules.proofStep(null))
        val s = source("ui/AdminScreens.kt")
        // After the app's own unlock the server is asked once where the proof stands; the app kept nothing for it.
        assertTrue(s.contains("else if (s.wasLocked) { s.wasLocked = false; s.comeBack(api) }"))
        assertTrue(s.contains("parseAdminProof(api.admin(\"admin_proof_status\").optJSONObject(\"proof\"))?.let { place(it) }"))
        assertTrue(s.contains("if (proof == null) comeBack(api)"))
        // The status is asked for there and nowhere else (it is never polled).
        assertEquals(1, Regex("admin_proof_status\"").findAll(s).count())
        assertFalse(source("ui/AdminUpdateScreen.kt").contains("admin_proof_status"))
        // The code goes alone: the server remembers the password step.
        assertTrue(s.contains("api.admin(\"admin_proof\", body = JSONObject().put(\"code\", code))"))
    }

    @Test fun aNewEmailedCodeIsAskedForWithThePassword() {
        assertTrue(AdminRules.passwordBody("typed", true).getBoolean("resend"))
        assertFalse(AdminRules.passwordBody("typed", false).has("resend"))
        val s = source("ui/AdminScreens.kt")
        assertTrue(s.contains("newEmail = true) }"))
        // The Microsoft route is offered only when the server's status says so.
        assertTrue(s.contains("microsoft = p.microsoft"))
        assertTrue(s.contains("if (s.microsoft) SecondaryButton(\"Confirm with Microsoft instead\""))
        // Locked out for a while: said, and the dialog closes.
        assertTrue(s.contains("e.status == 429 -> refused("))
    }

    @Test fun aStandingProofIsNotAskedAgainUntilItRunsOut() {
        val proved = parseAdminProof(JSONObject("""{"proved":true,"seconds_left":600,"lasts_minutes":10,"code_kind":"email","code_waiting":false,"microsoft":true}"""))
        val needs = form("f2").actions.single()
        assertFalse(AdminRules.askProofFirst(needs, proved, 0, 60_000))
        assertTrue(AdminRules.askProofFirst(needs, proved, 0, 596_000))
        assertTrue(AdminRules.askProofFirst(needs, null, 0, 0))
        // A button that does not say it needs one is sent; the server decides.
        assertFalse(AdminRules.askProofFirst(form("f1").actions[0], null, 0, 0))
        assertEquals("email", proved?.codeKind); assertTrue(proved!!.microsoft)
    }

    @Test fun eachAnswerToASaveIsUnderstood() {
        fun out(json: String, status: Int, network: Boolean = false) = AdminRules.outcome(JSONObject(json), status, network, JSONObject(json).optString("error"), "settings", emptyMap())
        val saved = out("""{"ok":true,"message":"Branding saved.","next":{"section":"settings","page":"settings","query":{},"anchor":"brand-h"},"proof":$proofOff}""", 200) as SaveOutcome.Saved
        assertEquals("Branding saved.", saved.message); assertEquals("brand-h", saved.next?.anchor); assertNull(saved.page)
        val drawn = out("""{"ok":true,"message":"Done.","next":null,"title":"Database upgrade","blocks":[{"type":"heading","level":2,"text":"What happened"}]}""", 200) as SaveOutcome.Saved
        assertEquals("What happened", (drawn.page!!.blocks.single() as AdminItem.Heading).text)
        val refused = out("""{"ok":false,"error":"Nothing was saved. 1 thing needs fixing: Enter the name.","errors":{"org":"Enter the name.","elsewhere":"Not a field here."}}""", 422) as SaveOutcome.Refused
        // Errors are tied to fields by id; one with no field stays in the summary.
        assertEquals(mapOf("org" to "Enter the name."), AdminRules.fieldErrors(form("f1"), refused.errors))
        val web = out("""{"ok":false,"website_only":true,"url":"https://example.invalid/qbo.php","error":"That step makes a file to download, which is done on the website."}""", 409) as SaveOutcome.Website
        assertEquals("https://example.invalid/qbo.php", web.url)
        // A single-use step's answer says nothing is proved any more: the next gated step asks again.
        val used = out("""{"ok":true,"message":"Saved.","next":{"section":"users","query":{}},"proof":$proofOff}""", 200) as SaveOutcome.Saved
        assertFalse(used.proof!!.proved); assertTrue(AdminRules.askProofFirst(form("f2").actions.single(), used.proof, 0, 0))
        assertTrue(out("""{"ok":false,"error":"Your account does not have access to that area."}""", 403) is SaveOutcome.Leave)
        assertTrue(out("""{"ok":false,"error":"Too many requests."}""", 429) is SaveOutcome.Refused)
        // No answer: the result is not known, and nothing is sent again.
        val unknown = AdminRules.outcome(null, 0, true, "No connection.", "settings", emptyMap()) as SaveOutcome.Unknown
        assertTrue(unknown.message.contains("It was not sent again"))
        // A server error that is not the server's own answer (PHP ended without answering, a gateway
        // gave up waiting) is not known either: never "Nothing was saved". The server's own 500 keeps its sentence.
        val foreign = AdminRules.outcome(org.json.JSONObject(), 502, false, "Something went wrong on the server. Nothing was saved.", "settings", emptyMap()) as SaveOutcome.Unknown
        assertTrue(foreign.message.contains("not known whether this was saved"))
        val own = out("""{"ok":false,"error":"That step stopped part way with a server error, so it may be half done."}""", 500) as SaveOutcome.Refused
        assertTrue(own.summary.contains("half done"))
        val screen = source("ui/AdminScreens.kt")
        // 4.49.0: the one place a save is sent from sends it by the form's family: admin_save for an administration section.
        assertEquals(1, Regex("\\.family\\.save\\b").findAll(screen).count()); assertEquals("admin_save", PageFamily.ADMIN.save)
    }

    @Test fun linksOpenOnlyWhereTheyShould() {
        assertEquals("web", AdminRules.linkKind("https://example.invalid/qbo.php", "https://example.invalid/api.php"))
        assertNull(AdminRules.linkKind("http://example.invalid/x", "https://example.invalid/api.php"))
        assertEquals("other", AdminRules.linkKind("mailto:someone@example.invalid", "https://example.invalid/api.php"))
        assertNull(AdminRules.linkKind("intent://x", "https://example.invalid/api.php"))
        assertNull(AdminRules.linkKind("javascript:alert(1)", "https://example.invalid/api.php"))
    }

    /* ---------- Software update ---------- */

    private fun status(installed: String, installing: Boolean = false, job: String? = null, interrupted: String? = null, pkg: String? = """{"version":"9.9.9","notes":"## Changes\n- One","website_files":10,"job_files":2,"files_removed":1,"kept":["config.php"],"problems":[],"can_install":true,"summary":"10 files."}""") =
        parseAdminUpdate(JSONObject("""{"installed_version":"$installed","source":"github","one_button":true,"available_version":"9.9.9","available_notes":"## Changes\n- One","last_checked":"today",
          "package":${pkg ?: "null"},"database":{"upgrade_needed":false,"message":""},"backup":{"newest":"x","fresh":true,"message":"A backup from today exists."},
          "interrupted":${interrupted ?: "null"},"installing":$installing,"job":${job ?: "null"},"minimum_app_build":null}"""))!!

    @Test fun theStatusIsRead() {
        val u = status("9.9.8")
        assertEquals("9.9.8", u.installed); assertEquals("9.9.9", u.available); assertTrue(u.oneButton && u.canInstall && u.backupFresh)
        assertEquals(listOf("config.php"), u.pkg!!.kept)
        assertFalse(u.running); assertFalse(u.canRestore)
        assertFalse(status("9.9.8", pkg = """{"version":"9.9.9","problems":["The signature does not match."],"can_install":false}""").canInstall)
        assertNull(parseAdminUpdate(null))
    }

    @Test fun anInstallIsFollowedToItsEnd() {
        val began = UpdateStarted("install", "9.9.9", 1_000_000_000_000L, 7)
        assertEquals(UpdateReport.Running, UpdateRules.report(began, status("9.9.8", installing = true)))
        assertEquals(UpdateReport.Running, UpdateRules.report(began, status("9.9.8", job = """{"state":"running","step":"install","from":"9.9.8","to":"9.9.9","finished_at":null,"message":""}""")))
        val done = UpdateRules.report(began, status("9.9.9", job = """{"state":"done","step":"install","from":"9.9.8","to":"9.9.9","finished_at":"2001-09-09T01:50:00+00:00","message":"Updated to version 9.9.9."}""")) as UpdateReport.Ended
        assertTrue(done.ok); assertEquals("Updated to version 9.9.9.", done.message)
        val failed = UpdateRules.report(began, status("9.9.8", job = """{"state":"failed","step":"install","from":"9.9.8","to":"9.9.9","finished_at":"2001-09-09T01:50:00+00:00","message":"A file could not be written."}""")) as UpdateReport.Ended
        assertFalse(failed.ok); assertEquals("A file could not be written.", failed.message)
    }

    @Test fun anInterruptedInstallIsReportedOnReturn() {
        val began = UpdateStarted("install", "9.9.9", 1_000_000_000_000L, 7)
        // The app was closed; no job record, but the server is on the new version.
        assertTrue((UpdateRules.report(began, status("9.9.9", pkg = null)) as UpdateReport.Ended).ok)
        // Cut off part way: said, and putting the previous files back is offered.
        val cut = UpdateRules.report(began, status("9.9.8", interrupted = """{"from":"9.9.8","to":"9.9.9","at":"today"}""")) as UpdateReport.Ended
        assertFalse(cut.ok); assertTrue(cut.canRestore); assertTrue(cut.message.contains("cut off part way"))
        // It never started: said plainly, nothing claimed.
        val never = UpdateRules.report(began, status("9.9.8")) as UpdateReport.Ended
        assertFalse(never.ok); assertTrue(never.message.contains("did not happen"))
        // An older job (ended long before this one began, or for another version) is not mistaken for this one.
        val old = UpdateRules.report(began, status("9.9.8", job = """{"state":"done","step":"install","from":"9.9.6","to":"9.9.7","finished_at":"2001-09-01T00:00:00+00:00","message":"Updated to version 9.9.7."}""")) as UpdateReport.Ended
        assertFalse(old.ok)
        // What was started survives the app being closed, for the same account only.
        val kept = UpdateStarted.parse(began.toJson(), 7)
        assertEquals(began, kept)
        assertNull(UpdateStarted.parse(began.toJson(), 8)); assertNull(UpdateStarted.parse("", 7)); assertNull(UpdateStarted.parse("{broken", 7))
    }

    @Test fun aRestoreIsFollowedToo() {
        val began = UpdateStarted("restore", "", 1_000_000_000_000L, 7)
        val back = UpdateRules.report(began, status("9.9.8", job = """{"state":"restored","step":"restore","from":"9.9.8","to":"9.9.9","finished_at":"2001-09-09T01:50:00+00:00","message":"The previous files are back."}""")) as UpdateReport.Ended
        assertTrue(back.ok)
        assertTrue((UpdateRules.report(began, status("9.9.8")) as UpdateReport.Ended).ok)
        val still = UpdateRules.report(began, status("9.9.8", interrupted = """{"from":"9.9.8","to":"9.9.9","at":"today"}""")) as UpdateReport.Ended
        assertFalse(still.ok); assertTrue(still.canRestore)
        val cut = AdminInterrupted("9.9.8", "9.9.9", "today")
        assertEquals("Put the files of version 9.9.8 back?", UpdateRules.restoreTitle(cut))
        assertTrue(UpdateRules.restoreText(cut).contains("9.9.9"))
    }

    @Test fun installIsSentOnceWithItsConfirmationsAndNeverAgain() {
        assertEquals("Install version 9.9.9?", UpdateRules.installTitle("9.9.9"))
        assertEquals("Install version 9.9.9", UpdateRules.installYes("9.9.9"))
        assertEquals(5_000L, UpdateRules.POLL_EVERY_MS)
        assertTrue(UpdateRules.keepPolling(0, 599_999)); assertFalse(UpdateRules.keepPolling(0, 600_000))
        val s = source("ui/AdminUpdateScreen.kt")
        // 4.45.0: what is sent is what the administrator confirmed, taken at the yes (ConfirmedStep), not read again later.
        assertTrue(s.contains("val body = UpdateRules.stepBody(confirmed)"))
        val sent = UpdateRules.stepBody(UpdateRules.confirmedStep("install", "9.9.9", true))
        assertEquals("install", sent.getString("step")); assertTrue(sent.getBoolean("confirm"))
        assertTrue(sent.getBoolean("have_backup")); assertEquals("9.9.9", sent.getString("version"))
        // The tick is asked before the confirmation that names the version.
        assertTrue(s.contains("missing = if (m.haveBackup) null else UpdateRules.BACKUP_MISSING"))
        assertTrue(s.contains("Confirm(UpdateRules.installTitle(pkg.version)"))
        // Noted before it is sent; after a lost connection the status is asked, the step is not repeated.
        assertTrue(s.indexOf("api.noteAdminUpdateStarted(step") < s.indexOf("api.admin(\"admin_update\", body = body, waitMs = AdminRules.LONG_WAIT_MS)"))
        val watch = s.substring(s.indexOf("fun watch("), s.indexOf("fun simple("))
        assertTrue(watch.contains("admin_update_status")); assertFalse(watch.contains("\"admin_update\""))
    }

    @Test fun theAppsNoteComparesVersions() {
        assertTrue(UpdateRules.newer("4.45.0", "4.44.1")); assertFalse(UpdateRules.newer("4.44.1", "4.44.1")); assertFalse(UpdateRules.newer("4.9.0", "4.10.0"))
        assertTrue(UpdateRules.appsNote("4.44.1", "4.45.0").contains("update this app"))
        assertTrue(UpdateRules.appsNote("4.45.0", "4.45.0").contains("needs no update now"))
        assertTrue(UpdateRules.appsNote("4.45.0", null).startsWith(UpdateRules.APPS_NOTE))
    }

    /* ---------- The leftovers of 4.45.0 ---------- */

    @Test fun changingServerCountsDraftsToo() {
        val both = serverChangeWarning(2, 1, "old.example.invalid")
        assertTrue(both.contains("2 items waiting to be sent to old.example.invalid")); assertTrue(both.contains("1 unsaved draft"))
        assertTrue(serverChangeWarning(0, 1, "old.example.invalid").contains("removes it from this phone"))
        assertEquals("Remove it and continue", serverChangeYes(1)); assertEquals("Remove them and continue", serverChangeYes(3))
        assertTrue(SecureStore.DRAFT_KEY.matches("cache.12.draft.note.5")); assertFalse(SecureStore.DRAFT_KEY.matches("cache.12.clients"))
    }

    @Test fun sessionLimitsAreSaidInWords() {
        val l = parseSessionLimits(SessionLimits(30, 720, 20, 10, 10).toJson())!!
        val words = sessionLimitsWords(l, admin = true)
        assertTrue(words.contains("not been used for 30 minutes, and for 12 hours at most"))
        assertTrue(words.contains("Confirming it is you for an administration change lasts 10 minutes."))
        assertFalse(sessionLimitsWords(l, admin = false).contains("administration"))
        assertEquals("1 day", minutesWords(1440)); assertEquals("90 minutes", minutesWords(90))
        assertNull(parseSessionLimits(null))
    }

    @Test fun profitabilityIsOfferedOnlyToThoseWhoCanOpenIt() {
        assertTrue(atProfitabilityShown { it == "billing" }); assertTrue(atProfitabilityShown { it == "admin" }); assertFalse(atProfitabilityShown { it == "clients" })
    }
}
