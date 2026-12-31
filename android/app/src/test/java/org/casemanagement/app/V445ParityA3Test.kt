package org.casemanagement.app

import org.casemanagement.app.ui.AT_SERVICES_PERMISSIONS
import org.casemanagement.app.ui.atCanAdd
import org.casemanagement.app.ui.atCanAssign
import org.casemanagement.app.ui.atCanEdit
import org.casemanagement.app.ui.atCanIssue
import org.casemanagement.app.ui.atChildDefaults
import org.casemanagement.app.ui.atChildQuery
import org.casemanagement.app.ui.atChildTitle
import org.casemanagement.app.ui.atComparisonText
import org.casemanagement.app.ui.atMatchCountWords
import org.casemanagement.app.ui.atMatches
import org.casemanagement.app.ui.atMoney
import org.casemanagement.app.ui.atRecordNoun
import org.casemanagement.app.ui.atRowLine
import org.casemanagement.app.ui.atSavedWords
import org.casemanagement.app.ui.atShown
import org.casemanagement.app.ui.atValidation
import org.casemanagement.app.ui.equipmentMatches
import org.casemanagement.app.ui.followupDraftFields
import org.casemanagement.app.ui.followupDraftKey
import org.casemanagement.app.ui.followupFromDraft
import org.casemanagement.app.ui.neededUntilRule
import org.casemanagement.app.ui.quoteLines
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import java.io.File

/** 4.45.0: AT services, equipment, follow-ups and procurement brought level with the iPhone app (package A3). */
class V445ParityA3Test {
    private fun source(name: String) = File("src/main/java/org/casemanagement/app/ui", name).readText()
    private fun field(key: String, label: String, type: String, required: Boolean = false) =
        JSONObject().put("key", key).put("label", label).put("type", type).put("required", required)

    @Test fun atListSearchesTitleAndStatusAndSaysTheCount() {
        assertTrue(atMatches("Braille display repair", "Open", ""))
        assertTrue(atMatches("Braille display repair", "Open", " braille "))
        assertTrue(atMatches("Braille display repair", "Open", "open"))
        assertFalse(atMatches("Braille display repair", "Open", "magnifier"))
        assertEquals("No records match.", atMatchCountWords(0))
        assertEquals("1 record match.", atMatchCountWords(1))
        assertEquals("3 records match.", atMatchCountWords(3))
        val at = source("AtServicesScreen.kt")
        assertTrue(at.contains("Field(\"Find a record\", q, { q = it }, hint = \"title or status\")"))
        assertTrue(at.contains("announce(view, atMatchCountWords(shown.size))"))
    }

    @Test fun atRowsNameTheirDateAndWriteItOut() {
        assertEquals("Active, Renewal date: Thursday, October 15, 2026", atRowLine("Active", "2026-10-15", "Renewal date", "2026-10-01 09:00:00"))
        assertEquals("Active, Due / effective date: Thursday, October 15, 2026", atRowLine("Active", "2026-10-15", null, null))
        assertTrue(atRowLine("Open", "", "Due date", "2026-10-01 09:00:00").startsWith("Open, updated Thursday, October 1"))
        assertEquals("Open", atRowLine("Open", null, null, null))
        assertEquals("Thursday, October 15, 2026", atShown("2026-10-15"))
        assertEquals("2026-13-45", atShown("2026-13-45"))
        assertEquals("Not returned", atShown("Not returned"))
    }

    @Test fun atAddEditIssueAndAssignFollowThePhonesRules() {
        val none = { _: String -> false }
        val billing = { p: String -> p == "billing" }
        val templates = { p: String -> p == "templates" }
        assertFalse(atCanAdd("trial_option", billing))
        assertFalse(atCanAdd("resource", none))
        assertTrue(atCanAdd("resource", templates))
        assertTrue(atCanAdd("repair", none))
        assertFalse(atCanEdit("resource", "Draft", null, 7, none))
        assertTrue(atCanEdit("resource", "Draft", null, 7, billing))
        assertFalse(atCanEdit("staff_profile", "Active", "8", 7, none))
        assertTrue(atCanEdit("staff_profile", "Active", "7", 7, none))
        assertTrue(atCanEdit("staff_profile", "Active", "8", 7) { it == "admin" })
        assertFalse(atCanEdit("reuse", "Redeployed", null, 7, billing))
        assertTrue(atCanEdit("reuse", "Ready", null, 7, none))
        assertTrue(atCanIssue("repair", "Open", false))
        assertFalse(atCanIssue("repair", "Resolved", false))
        assertFalse(atCanIssue("repair", "Cancelled", false))
        assertFalse(atCanIssue("repair", "Open", true))
        assertTrue(atCanIssue("reuse", "Ready", false))
        assertFalse(atCanIssue("reuse", "Intake", false))
        assertFalse(atCanIssue("trial", "Open", false))
        assertTrue(atCanAssign("resource", "Published"))
        assertFalse(atCanAssign("resource", "Draft"))
        assertFalse(atCanAssign("resource", "Archived"))
        assertTrue(atCanAssign("trial", "Draft"))
        assertEquals(listOf("clients", "equipment", "schedule", "admin", "billing"), AT_SERVICES_PERMISSIONS)
    }

    @Test fun aRelatedRecordStartsWithItsParentsClient() {
        assertEquals(mapOf("parent_id" to "12", "client_id" to "5"), atChildDefaults(12, "5"))
        assertEquals(mapOf("parent_id" to "12", "client_id" to ""), atChildDefaults(12, null))
        assertEquals(mapOf("kind" to "trial_option", "client_id" to "5"), atChildQuery("trial_option", "5"))
        assertEquals(mapOf("kind" to "license_seat"), atChildQuery("license_seat", "0"))
        assertEquals(mapOf("kind" to "license_seat"), atChildQuery("license_seat", null))
        assertEquals("Screen reader A (recommended)", atChildTitle("Screen reader A", 4, "trial", "4"))
        assertEquals("Screen reader B", atChildTitle("Screen reader B", 5, "trial", "4"))
        assertEquals("Seat 1", atChildTitle("Seat 1", 4, "license", "4"))
        val at = source("AtServicesScreen.kt")
        assertTrue(at.contains("api.call(\"at_list\", atChildQuery(kind, parentClient))"))
    }

    @Test fun atFormChecksTheServersRulesFirst() {
        val fields = listOf(field("client_id", "Client", "reference", true), field("due_date", "Due date", "date"),
            field("cost", "Cost", "money"), field("seats", "Seats", "integer"), field("ease", "Ease of use", "score"))
        assertEquals("client_id" to "Client is required.", atValidation(fields, mapOf("client_id" to " "), "2026-12-08"))
        assertEquals("due_date" to "Due date: enter a date such as 12/08/2026.", atValidation(fields, mapOf("client_id" to "5", "due_date" to "2026-02-30"), "2026-12-08"))
        assertEquals("cost", atValidation(fields, mapOf("client_id" to "5", "cost" to "1,234.567"), "2026-12-08")!!.first)
        assertEquals("seats" to "Seats: enter a whole number from 1 to 100000.", atValidation(fields, mapOf("client_id" to "5", "seats" to "0"), "2026-12-08"))
        assertEquals("seats", atValidation(fields, mapOf("client_id" to "5", "seats" to "1.5"), "2026-12-08")!!.first)
        assertEquals("ease" to "Ease of use: choose 1 through 5.", atValidation(fields, mapOf("client_id" to "5", "ease" to "6"), "2026-12-08"))
        assertNull(atValidation(fields, mapOf("client_id" to "5", "due_date" to "2026-12-31", "cost" to "12.50", "seats" to "100000", "ease" to "5"), "2026-12-08"))
        // 4.49.0: a comma only groups thousands (TypedNumber).
        assertNull(atMoney("12,50")); assertEquals("1234.50", atMoney("1,234.5"))
        assertEquals("cost", atValidation(fields, mapOf("client_id" to "5", "cost" to "12,50"), "2026-12-08")!!.first)
        assertTrue(atValidation(fields, mapOf("client_id" to "5", "cost" to "12,50"), "2026-12-08")!!.second.endsWith(": Use a period for decimals, for example 12.50."))
        assertEquals("12345678.00", atMoney(" 12345678 "))
        assertNull(atMoney("123456789"))
        assertNull(atMoney("12.505"))
        assertNull(atMoney("-3"))
    }

    @Test fun atWordsAreThePhones() {
        assertEquals("trial option", atRecordNoun("trial_option"))
        assertEquals("record", atRecordNoun("something_new"))
        assertEquals("Repair record saved.", atSavedWords("repair"))
        assertEquals("Device trial comparison saved.", atSavedWords("trial"))
        val at = source("AtServicesScreen.kt")
        assertTrue(at.contains("draftIncomplete = flag(res, \"truncated\")"))
        // 4.49.0: the server's warning, when the draft has one, is said with it.
        assertTrue(at.contains("announce(view, org.casemanagement.app.Casework.withWarning(if (draftIncomplete) AT_DRAFT_READY_INCOMPLETE else AT_DRAFT_READY, res))"))
        // The trial report goes to the share sheet, and the copy-only way is gone.
        assertTrue(at.contains("Intent.createChooser(send, \"Share the comparison report\")"))
        assertFalse(at.contains("Trial report copied"))
    }

    @Test fun theComparisonBuiltOnThePhoneReadsAsTheWebsites() {
        val record = JSONObject().put("title", "Screen reader comparison").put("status", "Complete")
            .put("values", JSONObject().put("goals", "Read mail").put("context", "Office").put("preferred_option", "4").put("rationale", " Fastest for mail. "))
        val children = listOf(
            JSONObject().put("id", 4).put("title", "Reader A").put("status", "Tried").put("values", JSONObject().put("device", "Reader A 2026").put("tested_on", "2026-10-15").put("cost", "1200")),
            JSONObject().put("id", 5).put("title", "Reader B").put("status", "Tried").put("values", JSONObject()),
        )
        val text = atComparisonText(record, children)
        assertTrue(text.startsWith("Screen reader comparison\nStatus: Complete\nGoals: Read mail\nContext: Office\n"))
        assertTrue(text.contains("\nReader A — Tried (recommended)\nDevice / software and version: Reader A 2026\nTrial date: Thursday, October 15, 2026\n"))
        assertTrue(text.contains("Estimated total cost: \$1,200.00"))
        assertTrue(text.contains("\nReader B — Tried\nDevice / software and version: Not recorded"))
        assertTrue(text.contains("Recommendation rationale:\nRecommended option: Reader A\nFastest for mail.\n"))
        assertTrue(text.endsWith("Scores are recorded staff observations, not a validated clinical assessment."))
        val empty = atComparisonText(JSONObject().put("title", "T").put("status", "Draft"), emptyList())
        assertTrue(empty.contains("No recommendation finalized."))
    }

    @Test fun equipmentSearchHoldAndReservationDates() {
        assertTrue(equipmentMatches("needs repair", "Braille display", "Braille", null, null, "Available", "Needs Repair"))
        assertTrue(equipmentMatches("on loan", "Braille display", null, null, "Jordan Example", "On Loan", "Good"))
        assertFalse(equipmentMatches("retired", "Braille display", null, null, null, "Available", "Good"))
        assertTrue(equipmentMatches("  ", "Braille display"))
        assertNull(neededUntilRule("2026-12-10", "2026-12-10"))
        assertNull(neededUntilRule("", "2026-12-10"))
        assertNull(neededUntilRule("2026-12-10", ""))
        assertEquals("Needed until: choose the day the need ends, on or after Needed from (12/10/2026).", neededUntilRule("2026-12-10", "2026-12-09"))
        val eq = source("EquipmentScreen.kt")
        assertTrue(eq.contains("if (e.held) Text(LOAN_HELD_TEXT)"))
        assertTrue(eq.contains("AT_SERVICES_PERMISSIONS.any { api.can(it) }"))
        assertTrue(eq.contains("neededUntilRule(from, until)"))
    }

    @Test fun aFollowUpsAnswersAreKeptOnlyWithTypedText() {
        assertEquals("followup-31", followupDraftKey(31))
        assertEquals(mapOf("barriers" to "", "notes" to " "), followupDraftFields("yes", "4", "", " "))
        assertEquals(mapOf("barriers" to "Charger lost", "notes" to "", "in_use" to "no", "satisfaction" to "2"), followupDraftFields("no", "2", "Charger lost", ""))
        assertEquals(mapOf("barriers" to "", "notes" to "Call back", "in_use" to "unanswered", "satisfaction" to "0"), followupDraftFields("", "", "", "Call back"))
        assertEquals(listOf("no", "2", "Charger lost", ""), followupFromDraft(mapOf("barriers" to "Charger lost", "notes" to "", "in_use" to "no", "satisfaction" to "2")))
        assertEquals(listOf("", "", "", "Call back"), followupFromDraft(mapOf("notes" to "Call back", "in_use" to "unanswered", "satisfaction" to "0")))
        assertNull(followupFromDraft(mapOf("barriers" to " ", "in_use" to "yes")))
        val eq = source("EquipmentScreen.kt")
        assertTrue(eq.contains("rememberDraft(api, followupDraftKey(f.optInt(\"id\")))"))
        assertTrue(eq.contains("DraftRestoredNotice(draft, FOLLOWUP_RESTORED)"))
        // Cleared once recorded, moved or skipped, and when discarded.
        // Round 2: recorded, moved or skipped is the server's answer (clear: the retry key goes too); a discard takes the
        // text and leaves the key of a send whose outcome is not known (FormDraft.discard).
        assertEquals(2, Regex("draft\\.clear\\(\\)").findAll(eq.substringAfter("private fun FollowupDialog")).count())
        assertEquals(3, Regex("draft\\.discard\\(\\)").findAll(eq.substringAfter("private fun FollowupDialog")).count())
    }

    @Test fun procurementShowsTheWarrantyAndQuoteNotesAndWorksiteStays() {
        assertEquals(listOf("Example Vendor, Two-year cover, \$1,299.00, chosen", "Q-17"), quoteLines("Example Vendor", "Two-year cover", "\$1,299.00", true, "Q-17"))
        assertEquals(listOf("Example Vendor, \$1,299.00", ""), quoteLines("Example Vendor", " ", "\$1,299.00", false, null))
        val p = source("ProcurementScreens.kt")
        assertTrue(p.contains("q.str(\"warranty_until\")?.let { \"Warranty until \" + dayText(it.take(10)) }"))
        val worksite = p.substringAfter("fun WorksiteScreen")
        assertTrue(worksite.contains("BackHandler(enabled = unsaved && !busy) { askLeave = true }"))
        assertTrue(worksite.contains("if (save()) notice = WORKSITE_SAVED"))
        assertTrue(worksite.contains("Text(WORKSITE_SAVE_AND_BACK)") && worksite.contains("Text(WORKSITE_DISCARD)") && worksite.contains("Text(WORKSITE_KEEP_EDITING)"))
        // The save sends what it did before: loaded_at and orig for the conflict check.
        assertTrue(worksite.contains("b.put(\"loaded_at\", it)") && worksite.contains("b.put(\"orig\", orig)"))
    }
}
