package org.casemanagement.app

import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import java.io.File

/**
 * 4.49.0: the app's own parser over the server's real answers for the page family
 * (tests/fixtures/pages449, written by tests/v449_pages_cases.php from the real server code with
 * made-up data). Each file is {"status": N, "answer": {...}}; what is asserted is read from the
 * file itself wherever it can be, so a fixture made again still has to agree with the parser.
 */
class V449PageFixturesTest {
    private val folder = File("../../tests/fixtures/pages449")

    private class Fixture(val status: Int, val answer: JSONObject)

    private fun fixture(name: String): Fixture {
        val file = File(folder, "$name.json")
        assertTrue("The server's page answers are missing: ${file.path} was not found (run from android/app; they are made by tests/v449_pages_cases.php).", file.isFile)
        val o = JSONObject(file.readText())
        return Fixture(o.getInt("status"), o.getJSONObject("answer"))
    }

    private fun read(name: String): Pair<JSONObject, AdminPage> = fixture(name).let { f ->
        assertEquals(name, 200, f.status)
        f.answer to parseAdminPage(f.answer, family = PageFamily.PAGE)
    }

    private fun strings(o: JSONObject?): Map<String, String> = if (o == null) emptyMap() else o.keys().asSequence().associateWith { o.get(it).toString() }

    /** The form blocks of an answer as the server sent them, in order (none of these pages has a form inside a table). */
    private fun sentForms(answer: JSONObject): List<JSONObject> = answer.getJSONArray("blocks").objects().filter { it.optString("type") == "form" }

    /** The page as the file has it: its title, where it is, every block, and the two administrator flags. */
    private fun assertPageAsSent(name: String, answer: JSONObject, page: AdminPage) {
        assertEquals(name, answer.getString("title"), page.title); assertTrue(name, page.title.isNotBlank())
        assertEquals(name, answer.getString("section"), page.section)
        assertEquals(name, strings(answer.optJSONObject("query")), page.query)
        assertEquals(name, PageFamily.PAGE, page.family)
        // Nothing the server sent is left out, and each block is read as what it is.
        val sent = answer.getJSONArray("blocks").objects()
        assertTrue(name, sent.isNotEmpty()); assertEquals(name, sent.size, page.blocks.size)
        sent.zip(page.blocks).forEach { (b, item) ->
            when (b.getString("type")) {
                "text" -> assertEquals(name, b.getString("text"), (item as AdminItem.Text).text)
                "heading" -> { item as AdminItem.Heading; assertEquals(name, b.getString("text"), item.text); assertEquals(name, b.str("anchor"), item.anchor) }
                "link" -> { item as AdminItem.Link; assertEquals(name, b.getString("label"), item.link.label); assertEquals(name, b.str("section"), item.link.section)
                    assertEquals(name, strings(b.optJSONObject("query")), item.link.query); assertEquals(name, PageFamily.PAGE, item.link.family) }
                "form" -> assertFormAsSent(name, b, (item as AdminItem.Form).form)
                else -> throw AssertionError("$name: a block of a type this test does not know: ${b.getString("type")}")
            }
        }
        assertEquals(name, answer.getBoolean("as_admin"), page.asAdmin)
        assertEquals(name, answer.getBoolean("admin_parts"), page.adminParts)
        assertEquals(name, answer.getJSONObject("proof").getBoolean("proved"), page.proof!!.proved)
        assertEquals(name, answer.getJSONObject("proof").getInt("seconds_left"), page.proof!!.secondsLeft)
        assertEquals(name, answer.getJSONObject("proof").getString("code_kind"), page.proof!!.codeKind)
    }

    /** A form as the file has it: where it is sent, every field, and each button with whether it needs proof of identity. */
    private fun assertFormAsSent(name: String, b: JSONObject, form: AdminForm) {
        assertEquals(name, b.getString("id"), form.id); assertEquals(name, b.getString("section"), form.section)
        assertEquals(name, b.getString("method"), form.method); assertEquals(name, PageFamily.PAGE, form.family)
        assertEquals(name, strings(b.optJSONObject("hidden")), strings(form.hidden))
        val fields = b.getJSONArray("fields").objects()
        assertEquals(name, fields.size, form.fields.size)
        fields.zip(form.fields).forEach { (f, field) ->
            assertEquals(name, f.getString("type"), field.type); assertEquals(name, f.getString("id"), field.id); assertEquals(name, f.getString("name"), field.name)
            assertEquals(name, f.getString("label"), field.label); assertEquals(name, f.optString("help"), field.help); assertEquals(name, f.getBoolean("required"), field.required)
            assertEquals(name, f.optString("value"), field.value)
            assertEquals(name, f.optJSONObject("limits")?.optInt("max_length")?.takeIf { it > 0 }, field.maxLength)
            assertEquals(name, f.optJSONArray("options").objects().map { it.getString("value") to it.getString("label") }, field.options.map { it.value to it.label })
        }
        val actions = b.getJSONArray("actions").objects()
        assertTrue(name, actions.isNotEmpty()); assertEquals(name, actions.size, form.actions.size)
        actions.zip(form.actions).forEach { (a, action) ->
            assertEquals(name, a.getString("label"), action.label); assertEquals(name, a.str("name"), action.name); assertEquals(name, a.optString("value"), action.value)
            assertEquals(name, a.getString("style"), action.style)
            // A button that saves under an administrator's powers is marked as needing proof; one with no mark does not.
            assertEquals(name + ": " + action.label, a.optBoolean("proof"), action.proof)
        }
    }

    @Test fun theListOfPagesIsReadByGroupWithItsAdministratorMark() {
        val f = fixture("pages")
        assertEquals(200, f.status)
        val home = parsePages(f.answer)
        val sent = f.answer.getJSONArray("pages").objects()
        assertTrue(sent.size > 10); assertEquals(sent.size, home.pages.size)
        // Every entry as it was sent, in the server's order.
        assertEquals(sent.map { PageEntry(it.getString("id"), it.getString("title"), it.getString("summary"), it.getString("group"), it.getBoolean("admin")) }, home.pages)
        // By group: the groups in the order they first appear, each with its own pages, none lost and none twice.
        val groups = home.groups
        assertEquals(sent.map { it.getString("group") }.distinct(), groups.map { it.first })
        assertEquals(sent.size, groups.sumOf { it.second.size })
        groups.forEach { (group, pages) -> assertEquals(group, sent.filter { it.getString("group") == group }.map { it.getString("id") }, pages.map { it.id }) }
        assertEquals("Billing", groups.first().first); assertEquals(listOf("invoices", "vr_portal"), groups.first().second.map { it.id })
        // The administrator pages are marked, and only they are: here, the Administration group.
        val admin = home.pages.filter { it.admin }
        assertEquals(sent.filter { it.getBoolean("admin") }.map { it.getString("id") }, admin.map { it.id })
        assertTrue(admin.isNotEmpty()); assertTrue(admin.all { it.group == "Administration" }); assertTrue(home.pages.filter { it.group != "Administration" }.none { it.admin })
        assertTrue(admin.any { it.id == "vendors" }); assertFalse(home.pages.first { it.id == "invoices" }.admin)
        assertEquals(AdminProof(proved = false, secondsLeft = 0, lastsMinutes = 10, codeKind = "email"), home.proof)
    }

    @Test fun anAdministratorPageIsReadWithItsFormsMarkedAsNeedingProof() {
        val (answer, page) = read("read_admin_page")
        assertPageAsSent("read_admin_page", answer, page)
        assertEquals("Vendor agreements", page.title); assertEquals("vendors", page.section)
        assertTrue(page.asAdmin); assertFalse(page.adminParts); assertFalse(page.proof!!.proved)
        // Each vendor's form saves under an administrator's powers, so each of its buttons needs proof first.
        assertEquals(sentForms(answer).size, page.forms.size); assertTrue(page.forms.size > 1)
        page.forms.forEach { form -> assertTrue(form.id, form.actions.isNotEmpty() && form.actions.all { it.proof }) }
        assertTrue(AdminRules.askProofFirst(page.forms.first().actions.first(), page.proof, 0L, 0L))
        // The field's id is the page's own (one per vendor); what is sent is its name.
        val first = page.forms.first()
        assertEquals("agreement_status_3", first.fields.first().id); assertEquals("agreement_status", first.fields.first().name)
        val body = AdminRules.saveBody(first, first.actions.first(), mapOf(first.fields.first().id to "Signed"), page.asAdmin)
        assertEquals("vendors", body.getString("page")); assertTrue(body.getBoolean("as_admin")); assertFalse(body.has("section"))
        assertEquals("Signed", body.getJSONObject("post").getString("agreement_status")); assertEquals("3", body.getJSONObject("post").getString("vendor_id"))
        assertEquals("1", body.getJSONObject("post").getString("save_vendor"))
    }

    @Test fun aStaffPageWithMoreForAnAdministratorSaysSoAndSavesAsStaff() {
        val (answer, page) = read("read_staff_page_admin_parts")
        assertPageAsSent("read_staff_page_admin_parts", answer, page)
        assertEquals("My credentials", page.title); assertEquals("credentials", page.section)
        assertFalse(page.asAdmin); assertTrue(page.adminParts)
        assertEquals(setOf("add-h"), page.anchors)
        // Drawn for the person's own record: the button needs no proof, and the save does not claim an administrator's powers.
        val form = page.forms.single(); val save = form.actions.single()
        assertEquals("Save the credential", save.label); assertFalse(save.proof)
        assertFalse(AdminRules.askProofFirst(save, page.proof, 0L, 0L))
        val body = AdminRules.saveBody(form, save, emptyMap(), page.asAdmin)
        assertEquals("credentials", body.getString("page")); assertFalse(body.has("as_admin"))
    }

    @Test fun aStaffPageDrawnAsAnAdministratorSendsItsFormsBackSayingSo() {
        val (answer, page) = read("read_staff_page_as_admin")
        assertPageAsSent("read_staff_page_as_admin", answer, page)
        assertTrue(page.title.startsWith("Credentials: ")); assertEquals("credentials", page.section); assertEquals(mapOf("user" to "4320"), page.query)
        assertTrue(page.asAdmin); assertFalse(page.adminParts); assertTrue(page.proof!!.proved); assertEquals(600, page.proof!!.secondsLeft)
        // The administrator's own link, to a page of the same family.
        val link = page.links.single()
        assertEquals("Everyone's credentials", link.label); assertEquals("credentials", link.section); assertEquals(mapOf("all" to "1"), link.query); assertEquals(PageFamily.PAGE, link.family)
        val form = page.forms.single(); val save = form.actions.single()
        assertTrue(save.proof); assertEquals("save_credential", save.name)
        // Proved a moment ago, so the save goes straight away; without that it is asked for first.
        assertFalse(AdminRules.askProofFirst(save, page.proof, 1_000L, 2_000L))
        assertTrue(AdminRules.askProofFirst(save, AdminProof(), 1_000L, 2_000L))
        // What is sent back: the page, the form's hidden fields, what was typed under each field's name, the button, and as_admin.
        val typed = mapOf("type" to "Other", "other_name" to "Synthetic Certificate", "expires_on" to "2027-06-30")
        val body = AdminRules.saveBody(form, save, typed, page.asAdmin)
        assertEquals("credentials", body.getString("page")); assertTrue(body.getBoolean("as_admin")); assertEquals(0, body.getJSONObject("query").length())
        val post = body.getJSONObject("post")
        assertEquals("4320", post.getString("user_id")); assertEquals("0", post.getString("credential_id")); assertEquals("1", post.getString("save_credential"))
        assertEquals("Other", post.getString("type")); assertEquals("Synthetic Certificate", post.getString("other_name")); assertEquals("2027-06-30", post.getString("expires_on"))
        assertEquals("", post.getString("number")); assertFalse(body.has("files"))
        // The same form of a page not drawn as an administrator never says as_admin.
        assertFalse(AdminRules.saveBody(form, save, typed, false).has("as_admin"))
    }

    @Test fun aPageThatEndedWithOnlyASentenceIsShownAsThatSentence() {
        val (answer, page) = read("read_page_that_ended")
        assertPageAsSent("read_page_that_ended", answer, page)
        assertEquals("Outcome risk flags", page.title)
        assertEquals(listOf<AdminItem>(AdminItem.Text("This AI tool is turned off. An administrator can enable it under AI assistant settings.")), page.blocks)
        assertTrue(page.forms.isEmpty()); assertTrue(page.links.isEmpty()); assertFalse(page.asAdmin); assertFalse(page.adminParts)
    }

    @Test fun aSaveThatWasDoneSaysTheServersSentenceAndWhereThePageWent() {
        val f = fixture("save_done")
        assertEquals(200, f.status)
        val o = AdminRules.outcome(f.answer, f.status, false, "", "credentials", mapOf("user" to "4320"), PageFamily.PAGE)
        assertTrue(o.toString(), o is SaveOutcome.Saved); o as SaveOutcome.Saved
        assertEquals(f.answer.getString("message"), o.message); assertEquals("Saved V449P Synthetic Certificate.", o.message)
        assertEquals(AdminNext("credentials", mapOf("user" to "4320"), null, PageFamily.PAGE), o.next)
        // The answer drew no page of its own: the next page is read.
        assertNull(o.page); assertTrue(o.proof!!.proved)
        assertEquals(listOf(AdminMessage("Saved V449P Synthetic Certificate.", "success")), parseAdminMessages(f.answer.optJSONArray("messages")))
    }

    @Test fun aRefusedSaveTiesItsErrorToTheFieldAndSaysWhereTheFormIs() {
        val f = fixture("save_field_errors")
        assertEquals(422, f.status)
        val o = AdminRules.outcome(f.answer, f.status, false, f.answer.getString("error"), "credentials", mapOf("user" to "4320"), PageFamily.PAGE)
        assertTrue(o.toString(), o is SaveOutcome.Refused); o as SaveOutcome.Refused
        assertEquals("Name the credential, since Other is chosen.", o.summary)
        assertEquals(strings(f.answer.getJSONObject("errors")), o.errors); assertEquals(mapOf("other_name" to "Name the credential, since Other is chosen."), o.errors)
        // The error belongs to a field of the form that was sent (the page read as an administrator): the one named other_name.
        val form = read("read_staff_page_as_admin").second.forms.single()
        val tied = AdminRules.fieldErrors(form, o.errors)
        assertEquals(o.errors, tied)
        assertEquals("other_name", form.fields.single { it.id in tied.keys }.name)
        // Where the website would show the refusal: the form's own part of the page.
        assertEquals(AdminNext("credentials", mapOf("user" to "4320"), "add-h", PageFamily.PAGE), o.next)
        assertTrue(read("read_staff_page_as_admin").second.anchors.contains(o.next!!.anchor))
        assertNotNull(o.proof)
    }

    @Test fun aSaveThatNeedsProofIsRecognised() {
        val f = fixture("save_proof_required")
        assertEquals(403, f.status)
        val o = AdminRules.outcome(f.answer, f.status, false, f.answer.getString("error"), "credentials", emptyMap(), PageFamily.PAGE)
        assertTrue(o.toString(), o is SaveOutcome.NeedsProof); o as SaveOutcome.NeedsProof
        assertEquals("Confirm it is you first: this change needs your password and a code again. Nothing was changed.", o.message)
        assertFalse(o.proof!!.proved); assertEquals("email", o.proof!!.codeKind); assertEquals("password", AdminRules.proofStep(o.proof))
        // The same 403 without the mark is a permission that was taken away, which leaves the page: the mark is what tells them apart.
        val unmarked = JSONObject(f.answer.toString()).also { it.remove("proof_required") }
        assertTrue(AdminRules.outcome(unmarked, 403, false, "x", "credentials", emptyMap(), PageFamily.PAGE) is SaveOutcome.Leave)
    }

    @Test fun everyFileInTheFolderIsOneThisTestReads() {
        assertTrue("The server's page answers are missing: ${folder.path} was not found (run from android/app; they are made by tests/v449_pages_cases.php).", folder.isDirectory)
        assertEquals(setOf("pages", "read_admin_page", "read_staff_page_admin_parts", "read_staff_page_as_admin", "read_page_that_ended", "save_done", "save_field_errors", "save_proof_required"),
            folder.listFiles { x -> x.extension == "json" }!!.map { it.nameWithoutExtension }.toSet())
    }
}
