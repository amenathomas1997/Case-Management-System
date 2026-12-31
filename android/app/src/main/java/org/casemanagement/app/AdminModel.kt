package org.casemanagement.app

import org.json.JSONArray
import org.json.JSONObject

/*
 * 4.45.0: administration in the app (the owner's decision: every setting can be changed on the
 * phone, software updates included). The server describes each of the website's administration
 * pages as blocks (admin_section) and takes a form back exactly as a browser would send it
 * (admin_save), so one renderer draws every section, and a section added or changed on the server
 * needs no new app. This file is the part with no Android in it: reading the blocks, building what
 * is sent, and the rules for the proof of identity and the software update. The unit tests
 * (V445AdminTest) run it over the contract's own examples.
 *
 * What is never kept: nothing here writes anywhere. An administration answer (staff names,
 * addresses, configuration) lives in memory for its screen only; a secret field's typed value and
 * the proof's password and codes live in memory until their request returns.
 */

/* ---------- The proof of identity's status ---------- */

/** Whether identity is proved right now for this app session, and how this account proves it. */
data class AdminProof(
    val proved: Boolean = false, val secondsLeft: Int = 0, val lastsMinutes: Int = 10,
    /** "authenticator" (the account's authenticator app) or "email" (a code is emailed). */
    val codeKind: String = "authenticator",
    /** The password step was done on this app session and its code is still awaited (for [codeSecondsLeft] more seconds). */
    val codeWaiting: Boolean = false,
    val codeSecondsLeft: Int = 0,
    /** The account signs in with Microsoft: "Confirm with Microsoft" is offered as well. */
    val microsoft: Boolean = false,
)

fun parseAdminProof(o: JSONObject?): AdminProof? = o?.let {
    AdminProof(it.optBoolean("proved"), it.optInt("seconds_left"), it.optInt("lasts_minutes", 10).takeIf { m -> m > 0 } ?: 10,
        it.optString("code_kind").ifEmpty { "authenticator" }, it.optBoolean("code_waiting"), it.optInt("code_seconds_left").coerceAtLeast(0), it.optBoolean("microsoft"))
}

/* ---------- The list of sections ---------- */

data class AdminSection(val id: String, val title: String, val summary: String, val group: String)
data class AdminWebsiteOnly(val title: String, val reason: String, val url: String?)
data class AdminHome(val sections: List<AdminSection>, val websiteOnly: List<AdminWebsiteOnly>, val proof: AdminProof?) {
    /** The sections under their group headings, groups in the order they first appear. */
    val groups: List<Pair<String, List<AdminSection>>> get() = sections.map { it.group }.distinct().map { g -> g to sections.filter { it.group == g } }
}

fun parseAdminSections(r: JSONObject): AdminHome = AdminHome(
    r.optJSONArray("sections").objects().mapNotNull { s -> s.str("id")?.let { AdminSection(it, s.str("title") ?: it, s.str("summary") ?: "", s.str("group") ?: "") } },
    r.optJSONArray("website_only").objects().mapNotNull { w -> w.str("title")?.let { AdminWebsiteOnly(it, w.str("reason") ?: "", w.str("url")) } },
    parseAdminProof(r.optJSONObject("proof")),
)

/* ---------- One section: its blocks ---------- */

/**
 * A link: to another section ([section], with [query]), or to a website page ([url]).
 * 4.49.0: [family] says which kind of page [section] is (an administration section, or a website
 * page in the app); [native] ("client" or "track", with [nativeId]) marks a record the app has a
 * screen of its own for.
 */
data class AdminLink(
    val label: String, val section: String?, val query: Map<String, String>, val anchor: String?, val url: String?, val external: Boolean,
    val family: PageFamily = PageFamily.ADMIN, val native: String? = null, val nativeId: Int = 0,
)

data class AdminOption(val value: String, val label: String, val group: String?, val help: String?, val disabled: Boolean) {
    /** The option as the list names it: plain, with its group in front when the menu has groups. */
    val shown: String get() = if (group.isNullOrBlank()) label else "$group: $label"
}

/**
 * One field of a form. [id] is unique in its answer (errors are keyed by it); [name] is the key it
 * is sent under. [value] is a text value, [values] a multiple choice's, [checked] a toggle's.
 */
data class AdminField(
    val type: String, val id: String, val name: String, val label: String, val help: String, val required: Boolean,
    val value: String = "", val values: List<String> = emptyList(), val checked: Boolean = false, val onValue: String = "1",
    val options: List<AdminOption> = emptyList(), val multiple: Boolean = false,
    val placeholder: String? = null, val maxLength: Int? = null, val min: String? = null, val max: String? = null, val step: String? = null,
    val lang: String? = null, val format: String? = null,
    /** Shown, not edited. */
    val readOnly: Boolean = false,
    /** False for a field a browser would not send either (a disabled one). */
    val sent: Boolean = true,
    val error: String? = null,
    /** A secret field: whether a value is stored (null when the page does not say). The value itself never arrives. */
    val stored: Boolean? = null,
    val accept: List<String> = emptyList(),
) {
    val isSecret: Boolean get() = type == "secret"
    val isFile: Boolean get() = type == "file"
}

/** A button of a form. [name] may be null (nothing extra is sent). */
data class AdminAction(
    val label: String, val name: String?, val value: String, val style: String, val confirm: String?, val proof: Boolean,
    val disabled: Boolean, val websiteOnly: Boolean, val reason: String?, val url: String?,
) {
    val danger: Boolean get() = style == "danger"
}

sealed class AdminItem {
    data class Heading(val level: Int, val text: String, val anchor: String?) : AdminItem()
    data class Text(val text: String) : AdminItem()
    data class Link(val link: AdminLink) : AdminItem()
    data class Table(val caption: String, val columns: List<String>, val rows: List<AdminRow>) : AdminItem()
    data class Form(val form: AdminForm) : AdminItem()
    /** An input field, inside a form. */
    data class Input(val field: AdminField) : AdminItem()
}

data class AdminRow(val title: String, val values: List<Pair<String, String>>, val links: List<AdminLink>, val forms: List<AdminForm>) {
    /** The row's text, a line each: its title, then "label: text" for each value. */
    val lines: List<String> get() = listOf(title).filter { it.isNotBlank() } + values.map { (l, t) -> if (l.isBlank()) t else "$l: $t" }
}

/**
 * A form as the server drew it. [section], [query] and [hidden] go back untouched. [websiteOnly]:
 * it posts to a page the apps do not run; its buttons open [url] on the website instead.
 */
class AdminForm(
    val id: String, val section: String, val method: String, val query: Map<String, String>, val hidden: JSONObject,
    val items: List<AdminItem>, val actions: List<AdminAction>, val websiteOnly: Boolean, val url: String?, val hasFile: Boolean,
    /** 4.49.0: the family its [section] belongs to: which action reads or saves it. */
    val family: PageFamily = PageFamily.ADMIN,
) {
    /** Every input field, tables inside the form included, in reading order. */
    val fields: List<AdminField> get() = items.flatMap { fieldsOf(it) }
    val isFilter: Boolean get() = method == "get"

    private fun fieldsOf(i: AdminItem): List<AdminField> = when (i) {
        is AdminItem.Input -> listOf(i.field)
        else -> emptyList()
    }
}

data class AdminMessage(val text: String, val type: String)

/** One section as read: its title, the notices to say on arrival, and its blocks top to bottom. */
class AdminPage(
    val section: String, val query: Map<String, String>, val title: String, val messages: List<AdminMessage>, val blocks: List<AdminItem>, val proof: AdminProof?,
    val family: PageFamily = PageFamily.ADMIN,
    /** 4.49.0: a website page drawn with an administrator's powers: its forms are sent back saying so. */
    val asAdmin: Boolean = false,
    /** 4.49.0: a website page that has more for an administrator once they have proved who they are. */
    val adminParts: Boolean = false,
) {
    /** Every form on the page, forms inside table rows included. */
    val forms: List<AdminForm> get() = blocks.flatMap { formsOf(it) }

    /**
     * 4.49.0: only the part under the heading with [anchor], to the next heading of its level or
     * above (a screen opened for one part of a page keeps showing that part, also after a save
     * drew the page whole). The page as it is when it has no such heading.
     */
    fun onlyPart(anchor: String?): AdminPage {
        if (anchor.isNullOrEmpty()) return this
        val start = blocks.indexOfFirst { it is AdminItem.Heading && it.anchor == anchor }
        if (start < 0) return this
        val level = (blocks[start] as AdminItem.Heading).level
        val rest = blocks.drop(start + 1)
        val end = rest.indexOfFirst { it is AdminItem.Heading && it.level <= level }
        return AdminPage(section, query, title, messages, listOf(blocks[start]) + (if (end < 0) rest else rest.take(end)), proof, family, asAdmin, adminParts)
    }

    private fun formsOf(i: AdminItem): List<AdminForm> = when (i) {
        is AdminItem.Form -> listOf(i.form) + i.form.items.flatMap { formsOf(it) }
        is AdminItem.Table -> i.rows.flatMap { it.forms }
        else -> emptyList()
    }

    val anchors: Set<String> get() = blocks.mapNotNull { (it as? AdminItem.Heading)?.anchor }.toSet()

    /** 4.49.0: every link on the page, in reading order: its own, a table row's, and those inside a form. */
    val links: List<AdminLink> get() = blocks.flatMap { linksOf(it) }

    private fun linksOf(i: AdminItem): List<AdminLink> = when (i) {
        is AdminItem.Link -> listOf(i.link)
        is AdminItem.Table -> i.rows.flatMap { r -> r.links + r.forms.flatMap { f -> f.items.flatMap { linksOf(it) } } }
        is AdminItem.Form -> i.form.items.flatMap { linksOf(it) }
        else -> emptyList()
    }
}

private fun stringMap(o: JSONObject?): Map<String, String> =
    if (o == null) emptyMap() else o.keys().asSequence().filter { !o.isNull(it) }.associateWith { o.optString(it) }

/** [family]: the family of the page the link came in (4.49.0); the link is of that family unless it is marked with another. */
fun parseAdminLink(o: JSONObject, family: PageFamily = PageFamily.ADMIN): AdminLink? {
    val label = o.str("label") ?: return null
    val section = o.str("section")
    val url = o.str("url")
    if (section == null && url == null) return null
    // 4.49.0: a record the app has its own screen for: only "client" and "track", and only with the record's number.
    val native = o.str("native")?.takeIf { it in PageRules.NATIVE && section != null && o.optInt("id") > 0 }
    return AdminLink(label, section, stringMap(o.optJSONObject("query")), o.str("anchor"), url, o.optBoolean("external") || section == null,
        PageFamily.of(o.str("family"), family), native, if (native != null) o.optInt("id") else 0)
}

fun parseAdminMessages(a: JSONArray?): List<AdminMessage> =
    a.objects().mapNotNull { m -> m.str("text")?.let { AdminMessage(it, m.optString("type").ifEmpty { "success" }) } }

private val INPUT_TYPES = setOf("text", "multiline", "number", "toggle", "choice", "date", "time", "datetime", "colour", "secret", "file")

fun parseAdminField(o: JSONObject): AdminField? {
    val name = o.str("name") ?: return null
    // A kind of field this app does not know yet (a later server): typed as text, so it can still be changed.
    val type = o.optString("type").takeIf { it in INPUT_TYPES } ?: "text"
    val limits = o.optJSONObject("limits")
    val multiple = o.optBoolean("multiple")
    val raw = o.opt("value")
    return AdminField(
        type = type, id = o.str("id") ?: name, name = name, label = o.str("label") ?: name, help = o.str("help") ?: "", required = o.optBoolean("required"),
        value = if (raw is String) raw else if (raw is Number) raw.toString() else "",
        values = if (raw is JSONArray) raw.strings() else emptyList(),
        checked = raw == true,
        onValue = if (o.has("on_value") && !o.isNull("on_value")) o.optString("on_value") else "1",
        options = o.optJSONArray("options").objects().map { p ->
            AdminOption(if (p.isNull("value")) "" else p.optString("value"), p.str("label") ?: p.optString("value"), p.str("group"), p.str("help"), p.optBoolean("disabled"))
        },
        multiple = multiple,
        placeholder = o.str("placeholder"),
        maxLength = limits?.optInt("max_length")?.takeIf { it > 0 },
        min = limits?.str("min"), max = limits?.str("max"), step = limits?.str("step"),
        lang = o.str("lang"), format = o.str("format"),
        readOnly = o.optBoolean("read_only") || o.optBoolean("disabled"),
        sent = !(o.optBoolean("disabled") || (o.has("send") && !o.optBoolean("send", true))),
        error = o.str("error"),
        stored = if (o.has("stored") && !o.isNull("stored")) o.optBoolean("stored") else null,
        accept = o.optJSONArray("accept").strings(),
    )
}

fun parseAdminAction(o: JSONObject): AdminAction? {
    val label = o.str("label") ?: return null
    return AdminAction(label, o.str("name"), if (o.isNull("value")) "" else o.optString("value"), o.optString("style").ifEmpty { "secondary" },
        o.str("confirm"), o.optBoolean("proof"), o.optBoolean("disabled"), o.optBoolean("website_only"), o.str("reason"), o.str("url"))
}

fun parseAdminForm(o: JSONObject, family: PageFamily = PageFamily.ADMIN): AdminForm = AdminForm(
    id = o.str("id") ?: "f", section = o.optString("section"), method = if (o.optString("method") == "get") "get" else "post",
    query = stringMap(o.optJSONObject("query")), hidden = o.optJSONObject("hidden") ?: JSONObject(),
    items = parseAdminItems(o.optJSONArray("fields"), inForm = true, family = family),
    actions = o.optJSONArray("actions").objects().mapNotNull { parseAdminAction(it) },
    websiteOnly = o.optBoolean("website_only"), url = o.str("url"), hasFile = o.optBoolean("has_file"),
    family = PageFamily.of(o.str("family"), family),
)

/** The blocks of a page, or the items of a form ([inForm]: fields are read too), in order. What is not understood is left out. */
fun parseAdminItems(a: JSONArray?, inForm: Boolean = false, family: PageFamily = PageFamily.ADMIN): List<AdminItem> = a.objects().mapNotNull { o ->
    // In a form, "text" is a text field (it has a name); a paragraph there is a "note".
    if (inForm && o.has("name") && o.optString("type") !in setOf("heading", "note", "link", "table", "form")) return@mapNotNull parseAdminField(o)?.let { AdminItem.Input(it) }
    when (o.optString("type")) {
        "heading" -> o.str("text")?.let { AdminItem.Heading(o.optInt("level", if (inForm) 3 else 2).coerceIn(2, 4), it, o.str("anchor")) }
        "text", "note" -> o.str("text")?.let { AdminItem.Text(it) }
        "link" -> parseAdminLink(o, family)?.let { AdminItem.Link(it) }
        "table" -> AdminItem.Table(o.str("caption") ?: "", o.optJSONArray("columns").strings(), o.optJSONArray("rows").objects().map { r ->
            AdminRow(r.str("title") ?: "",
                r.optJSONArray("values").objects().mapNotNull { v -> v.str("text")?.let { (v.str("label") ?: "") to it } },
                r.optJSONArray("links").objects().mapNotNull { parseAdminLink(it, family) },
                r.optJSONArray("forms").objects().map { parseAdminForm(it, family) })
        })
        "form" -> AdminItem.Form(parseAdminForm(o, family))
        else -> if (inForm && o.has("name")) parseAdminField(o)?.let { AdminItem.Input(it) } else o.str("text")?.let { AdminItem.Text(it) }
    }
}

/**
 * The answer to admin_section, or the page a save drew in its own answer ([fallbackSection] and [fallbackQuery]: where it was asked).
 * 4.49.0: and the answer to page_read or page_save ([family] PAGE), which also says whether the page was drawn with an
 * administrator's powers (as_admin) and whether it has more for one who proves who they are (admin_parts).
 */
fun parseAdminPage(r: JSONObject, fallbackSection: String = "", fallbackQuery: Map<String, String> = emptyMap(), family: PageFamily = PageFamily.ADMIN): AdminPage {
    val asAdmin = family == PageFamily.PAGE && r.optBoolean("as_admin")
    return AdminPage(
        r.str("section") ?: fallbackSection, if (r.has("query")) stringMap(r.optJSONObject("query")) else fallbackQuery,
        r.str("title") ?: "", parseAdminMessages(r.optJSONArray("messages")), parseAdminItems(r.optJSONArray("blocks"), family = family), parseAdminProof(r.optJSONObject("proof")),
        family, asAdmin, family == PageFamily.PAGE && !asAdmin && r.optBoolean("admin_parts"),
    )
}

/* ---------- What is sent ---------- */

/** A file chosen for a file field: memory only, sent once with its form. */
class AdminFile(val name: String, val bytes: ByteArray)

/** Where the website would go after a save. 4.49.0: [family], [native] and [nativeId] as an [AdminLink]'s. */
data class AdminNext(
    val section: String, val query: Map<String, String>, val anchor: String?,
    val family: PageFamily = PageFamily.ADMIN, val native: String? = null, val nativeId: Int = 0,
)

/** What a save's answer means for the screen. */
sealed class SaveOutcome {
    /** Saved: say [message], then read [next] (or show [page], the page as the server drew it in its answer). */
    data class Saved(val message: String, val next: AdminNext?, val page: AdminPage?, val proof: AdminProof?) : SaveOutcome()
    /**
     * Refused: nothing was saved and what was typed stays. [errors] are by field id. 4.49.0: [next] is where the
     * website would show the refusal (the form's own part of the page); the screen stays where it is, with the
     * errors on their fields, so what was typed is not lost.
     */
    data class Refused(val summary: String, val errors: Map<String, String>, val proof: AdminProof?, val next: AdminNext? = null) : SaveOutcome()
    /** Identity must be confirmed first; then the same request is sent once more. */
    data class NeedsProof(val message: String, val proof: AdminProof?) : SaveOutcome()
    /** The step is done on the website. */
    data class Website(val message: String, val url: String?) : SaveOutcome()
    /** The permission was taken away: say so and leave Administration. */
    data class Leave(val message: String) : SaveOutcome()
    /** No answer came: whether it was saved is not known. Never sent again by the app. */
    data class Unknown(val message: String) : SaveOutcome()
}

object AdminRules {
    const val PERMISSION = "admin"

    /** The Administration entry shows only once `me` has said the account holds the Administration permission. */
    fun entryShown(permsLoaded: Boolean, perms: List<String>): Boolean = permsLoaded && perms.contains(PERMISSION)

    /** How long to wait for an ordinary administration answer, a download, and a step that runs to its end on the server. */
    const val WAIT_MS = 60_000
    const val DOWNLOAD_WAIT_MS = 120_000
    const val LONG_WAIT_MS = 600_000

    /** A save in these sections can run for minutes (a database upgrade, an install from the website's own page). */
    fun saveWaitMs(section: String): Int = if (section == "upgrade" || section == "update") LONG_WAIT_MS else DOWNLOAD_WAIT_MS

    /** Under a secret field: only whether one is stored. Null when the page does not say. */
    fun secretNote(stored: Boolean?): String? = when (stored) {
        true -> "A value is stored. Leave empty to keep it"
        false -> "Nothing stored"
        null -> null
    }

    /** A field's hint, read as part of its label: the server's help, an example, and its limits. */
    fun hint(f: AdminField): String? = listOfNotNull(
        if (f.isSecret) secretNote(f.stored) else null,
        f.help.trim().trimEnd('.').takeIf { it.isNotEmpty() },
        f.placeholder?.trim()?.takeIf { it.isNotEmpty() && !f.isSecret }?.let { "for example $it" },
        when {
            f.type != "number" -> null
            f.min != null && f.max != null -> "from ${f.min} to ${f.max}"
            f.min != null -> "${f.min} or more"
            f.max != null -> "${f.max} or less"
            else -> null
        },
        f.maxLength?.takeIf { f.type == "text" && it <= 20 }?.let { "at most $it characters" },
    ).joinToString("; ").takeIf { it.isNotEmpty() }

    /** What a field holds now: what the person entered ([entered], by field id), or what the server sent. */
    fun text(f: AdminField, entered: Map<String, Any>): String = entered[f.id] as? String ?: f.value
    fun ticked(f: AdminField, entered: Map<String, Any>): Boolean = entered[f.id] as? Boolean ?: f.checked
    fun picked(f: AdminField, entered: Map<String, Any>): List<String> = (entered[f.id] as? List<*>)?.map { it.toString() } ?: f.values

    /**
     * The form as a browser would post it: its hidden values, every field under its own name
     * (changed or not), and the pressed button. Left out, as a browser leaves them out: a secret or
     * a file the person did not touch, a toggle that is off, a multiple choice with nothing ticked,
     * and a disabled field. A read-only field goes back as it came.
     */
    fun post(form: AdminForm, action: AdminAction?, entered: Map<String, Any>): JSONObject {
        val post = JSONObject()
        form.hidden.keys().forEach { post.put(it, form.hidden.get(it)) }
        for (f in form.fields) {
            if (!f.sent) continue
            when {
                f.isSecret -> (entered[f.id] as? String)?.takeIf { it.isNotEmpty() }?.let { post.put(f.name, it) }
                f.isFile -> { }
                f.type == "toggle" -> if (if (f.readOnly) f.checked else ticked(f, entered)) post.put(f.name, f.onValue)
                f.type == "choice" && f.multiple -> (if (f.readOnly) f.values else picked(f, entered)).takeIf { it.isNotEmpty() }?.let { post.put(f.name, JSONArray(it)) }
                f.type == "choice" -> {
                    val v = if (f.readOnly) f.value else text(f, entered)
                    // Radio buttons with none chosen send nothing; a menu always sends its choice.
                    if (v.isNotEmpty() || f.options.any { it.value.isEmpty() }) post.put(f.name, v)
                }
                else -> post.put(f.name, if (f.readOnly) f.value else text(f, entered))
            }
        }
        if (action?.name != null) post.put(action.name, action.value)
        return post
    }

    /** The files chosen in [form], by field name, or null when there are none. */
    fun files(form: AdminForm, entered: Map<String, Any>): JSONObject? {
        val out = JSONObject()
        for (f in form.fields) if (f.isFile && f.sent) (entered[f.id] as? AdminFile)?.let {
            out.put(f.name, JSONObject().put("name", it.name).put("data", java.util.Base64.getEncoder().encodeToString(it.bytes)))
        }
        return out.takeIf { it.length() > 0 }
    }

    /**
     * The whole admin_save request for [form] with [action] pressed. 4.49.0: or the whole page_save
     * request, for a form of a website page (its id goes under "page"); [asAdmin]: the page it is on
     * was drawn with an administrator's powers, which a page's form says when it is sent back.
     */
    fun saveBody(form: AdminForm, action: AdminAction?, entered: Map<String, Any>, asAdmin: Boolean = false): JSONObject {
        val q = JSONObject()
        form.query.forEach { (k, v) -> q.put(k, v) }
        val body = JSONObject().put(form.family.key, form.section).put("query", q).put("post", post(form, action, entered))
        files(form, entered)?.let { body.put("files", it) }
        if (asAdmin && form.family == PageFamily.PAGE) body.put("as_admin", true)
        return body
    }

    /** 4.49.0: the request that reads a page of either family: its id under the family's key, its query, and the one part to show. */
    fun readBody(t: PageTarget): JSONObject {
        val body = JSONObject().put(t.family.key, t.section)
        if (t.query.isNotEmpty()) body.put("query", JSONObject().also { o -> t.query.forEach { (k, v) -> o.put(k, v) } })
        if (t.family == PageFamily.PAGE && !t.part.isNullOrEmpty()) body.put("part", t.part)
        return body
    }

    /**
     * A filter form (method get): the section's query to read it again with. 4.49.0: a query is text by name, so a
     * group of ticked boxes (Custom reports' columns) travels as ONE text: its chosen values, EACH followed by
     * [LIST_SEPARATOR] ("city\u001F", "name\u001Fstatus\u001F"), so one ticked box is still told from plain text.
     * The server splits it for the page and sends it back the same way, so reading again keeps the choice. With
     * nothing chosen the name is left out (also when the query the form came with had it).
     */
    fun filterQuery(form: AdminForm, action: AdminAction?, entered: Map<String, Any>): Map<String, String> {
        val q = LinkedHashMap(form.query)
        form.hidden.keys().forEach { k -> (form.hidden.opt(k) as? String)?.let { q[k] = it } }
        for (f in form.fields) {
            if (!f.sent || f.isSecret || f.isFile) continue
            if (f.multiple) {
                val chosen = (if (f.readOnly) f.values else picked(f, entered)).filter { it.isNotEmpty() }
                if (chosen.isEmpty()) q.remove(f.name) else q[f.name] = chosen.joinToString("") { it + LIST_SEPARATOR }
                continue
            }
            if (f.type == "toggle") { if (ticked(f, entered)) q[f.name] = f.onValue } else q[f.name] = text(f, entered)
        }
        if (action?.name != null) q[action.name] = action.value
        return q
    }

    /** 4.49.0: what follows each item of a list in a page's query: U+001F, the unit separator (no value a person can choose holds it). */
    const val LIST_SEPARATOR = "\u001F"

    /** [entered] without anything typed in [fields]' secret and file fields (after a save returns: never kept). */
    fun withoutSecrets(fields: List<AdminField>, entered: Map<String, Any>): Map<String, Any> {
        val drop = fields.filter { it.isSecret || it.isFile }.map { it.id }.toSet()
        return entered.filterKeys { it !in drop }
    }

    /** [entered] without [form]'s fields (it was saved: the server's values are the ones to show). */
    fun withoutForm(form: AdminForm, entered: Map<String, Any>): Map<String, Any> {
        val drop = form.fields.map { it.id }.toSet()
        return entered.filterKeys { it !in drop }
    }

    /** Whether the proof read at [receivedAt] still stands at [now] (with a few seconds in hand for the request). */
    fun provedNow(proof: AdminProof?, receivedAt: Long, now: Long): Boolean =
        proof != null && proof.proved && now - receivedAt < (proof.secondsLeft - PROOF_MARGIN_SECONDS) * 1000L

    const val PROOF_MARGIN_SECONDS = 5

    /** A proof id as the server makes it (64 hex digits); anything else is not kept or sent. */
    fun isProofId(s: String?): Boolean = s != null && Regex("^[a-f0-9]{64}$").matches(s)

    /** Whether to ask for the proof before sending: the button says it needs one and none stands. The server checks either way. */
    fun askProofFirst(action: AdminAction?, proof: AdminProof?, receivedAt: Long, now: Long): Boolean =
        action?.proof == true && !provedNow(proof, receivedAt, now)

    /** Why the proof is asked, said in the dialog before anything is typed. */
    fun proofWhy(serverMessage: String?, proof: AdminProof?): String =
        // The server's own sentence when it refused the step; the app's when it asks before sending.
        (serverMessage?.takeIf { it.isNotBlank() } ?: ("This change needs your password and a code first: enter your account password, then " +
            (if (proof?.codeKind == "email") "the 6-digit code that is emailed to you" else "the 6-digit code from your authenticator app") + ". Nothing has been changed yet.")) +
            " " + PROOF_KEEPS

    const val PROOF_KEEPS = "What you typed is kept, and is sent once you have confirmed."

    /** Coming back to the code (after the mail or authenticator app, or the app lock): the password is not asked again while its code is awaited. */
    fun codeWaitingNotice(p: AdminProof): String =
        "Your password was already confirmed. Enter the 6-digit code " + (if (p.codeKind == "email") "from the email sent to you" else "from your authenticator app") +
            (if (p.codeSecondsLeft > 0) ": there " + ((p.codeSecondsLeft + 59) / 60).let { m -> if (m == 1) "is about 1 minute" else "are about $m minutes" } + " left to enter it." else ".")

    /** Where the proof dialog starts, from the server's status: at the code while one is awaited, else at the password. */
    fun proofStep(p: AdminProof?): String = if (p?.codeWaiting == true) "code" else "password"

    /** The password step's request. [resend]: a new emailed code is asked for (codes sent earlier stop working). */
    fun passwordBody(password: String, resend: Boolean): JSONObject = JSONObject().put("password", password).also { if (resend) it.put("resend", true) }

    const val PROOF_TITLE = "Confirm it is you"
    const val PROOF_CANCELLED = "Nothing was changed. What you typed is still here."

    /** What a save's answer means. [status] 0 with [network]: no answer came. */
    fun outcome(reply: JSONObject?, status: Int, network: Boolean, message: String, section: String, query: Map<String, String>, family: PageFamily = PageFamily.ADMIN): SaveOutcome {
        val r = reply ?: JSONObject()
        val proof = parseAdminProof(r.optJSONObject("proof"))
        if (network) return SaveOutcome.Unknown(unknownResult(family))
        val n = r.optJSONObject("next")?.let { o ->
            o.str("section")?.let {
                val native = o.str("native")?.takeIf { k -> k in PageRules.NATIVE && o.optInt("id") > 0 }
                AdminNext(it, stringMap(o.optJSONObject("query")), o.str("anchor"), PageFamily.of(o.str("family"), family), native, if (native != null) o.optInt("id") else 0)
            }
        }
        if (status in 200..299 && r.optBoolean("ok")) {
            val page = if (n == null && r.has("blocks")) parseAdminPage(r, section, query, family) else null
            // 4.49.0: a website page may answer with an empty message: then the app says nothing of its own
            // (the page it drew, or the page it went to, says what there is to say).
            val said = r.str("message") ?: if (family == PageFamily.PAGE && r.has("message")) "" else "Done."
            return SaveOutcome.Saved(said, n, page, proof)
        }
        if (status == 403 && r.optBoolean("proof_required")) return SaveOutcome.NeedsProof(message, proof)
        if (r.optBoolean("website_only")) return SaveOutcome.Website(message, r.str("url"))
        if (status == 403) return SaveOutcome.Leave(message)
        // A server error that is not the server's own answer (the web server's page when PHP ended
        // without answering, a gateway that gave up waiting): it may have been saved. Never "Nothing was saved".
        if (status >= 500 && !r.has("ok")) return SaveOutcome.Unknown(unknownResult(family))
        val errors = stringMap(r.optJSONObject("errors"))
        return SaveOutcome.Refused(message, errors, proof, n)
    }

    const val UNKNOWN_RESULT = "No answer came from the server, so it is not known whether this was saved. It was not sent again. " +
        "What you typed is still here. Read the section again to see what the server has now, then save again only if it is needed."

    /** 4.49.0: [UNKNOWN_RESULT] in the family's own word ("section", or "page"). */
    fun unknownResult(family: PageFamily): String = UNKNOWN_RESULT.replace("Read the section again", "Read the ${family.noun} again")

    /** 4.49.0: said when the app read the page again by itself after a save that got no answer. */
    fun rereadAfterUnknown(family: PageFamily): String = "No answer came from the server, so it is not known whether this was done. It was not sent again. " +
        "The ${family.noun} below was read again: check it before trying again."

    /** The errors that belong to a field of [form] (by field id); the rest are in the summary only. */
    fun fieldErrors(form: AdminForm, errors: Map<String, String>): Map<String, String> {
        val ids = form.fields.map { it.id }.toSet()
        return errors.filterKeys { it in ids }
    }

    /**
     * A confirmation's title: the button's own name as a question. 4.45.0: when the server sent no
     * question of its own and the button does not say what it acts on ("Delete"), the title names
     * [what] (the row the button is in, or the heading it is under): "Delete: Front desk tablet?".
     */
    fun confirmTitle(action: AdminAction, what: String? = null): String {
        val label = action.label.trimEnd('.', '?', ' ')
        val named = what?.trim()?.trimEnd('.', '?', ':', ' ').orEmpty()
        return if (action.confirm != null || named.isEmpty() || label.contains(named, ignoreCase = true)) "$label?" else "$label: $named?"
    }

    /**
     * What the form [formId] is about, from the page it is on: the first line of the table row it is
     * in, or the heading it is under; null when the page says neither.
     */
    fun formAbout(blocks: List<AdminItem>, formId: String): String? {
        var heading: String? = null
        for (b in blocks) when (b) {
            is AdminItem.Heading -> heading = b.text
            is AdminItem.Table -> b.rows.firstOrNull { r -> r.forms.any { it.id == formId } }?.let { r -> return r.lines.firstOrNull() ?: b.caption.ifBlank { heading } }
            is AdminItem.Form -> {
                if (b.form.id == formId) return heading
                formAbout(b.form.items, formId)?.let { return it }
            }
            else -> { }
        }
        return null
    }

    /** What is read for one tick box of a group of them: the field's name, then the option ("Reminder days: Monday"). */
    fun tickSpoken(fieldLabel: String, option: String, required: Boolean): String =
        fieldLabel.trim().trimEnd(':') + (if (required) " (required)" else "") + ": " + option

    /** A date-and-time field's one value ("2026-12-08T14:30"): nothing until there is a date; a date alone is midnight. */
    fun dateTime(day: String, time: String): String = if (day.isBlank()) "" else day + "T" + time.ifBlank { "00:00" }

    /** A button whose step is done on the website. */
    fun websiteLabel(label: String): String = "$label (on the website)"
    const val WEBSITE_STEP = "This step is done on the website. The page opens inside the app; you may need to sign in to the website there."
    const val OPEN_WEBSITE = "Open the website page"

    /**
     * Whether [url] may be opened from an administration page: a web address (https; plain http only
     * for a server that is itself on http, a test build), or a mail or telephone link.
     */
    fun linkKind(url: String, apiBase: String): String? {
        val u = url.trim()
        return when {
            u.startsWith("https://") -> "web"
            u.startsWith("http://") && apiBase.startsWith("http://") -> "web"
            u.startsWith("mailto:") || u.startsWith("tel:") -> "other"
            else -> null
        }
    }

    /** The largest picture or file sent with a form. */
    const val MAX_FILE_BYTES = 5 * 1024 * 1024
    const val FILE_TOO_BIG = "That file is larger than 5 MB, so it was not chosen. Choose a smaller one."
}

/**
 * A save that waits for the proof of identity: the request exactly as it was built when the button
 * was pressed, so confirming identity sends what was typed and nothing is typed again. It is sent
 * once more, never twice: [takeForRetry] gives it the first time only.
 */
class PendingSave(val form: AdminForm, val action: AdminAction?, val body: JSONObject) {
    var retried = false
        private set

    fun takeForRetry(): JSONObject? = if (retried) null else { retried = true; body }
}

/* ---------- Software update ---------- */

data class AdminPackage(
    val version: String, val notes: String, val websiteFiles: Int, val jobFiles: Int, val filesRemoved: Int,
    val kept: List<String>, val problems: List<String>, val canInstall: Boolean, val summary: String,
)

data class AdminJob(val state: String, val step: String, val from: String, val to: String, val finishedAt: String?, val message: String)
data class AdminInterrupted(val from: String, val to: String, val at: String)

data class AdminUpdate(
    val installed: String, val source: String, val oneButton: Boolean, val available: String?, val availableNotes: String, val lastChecked: String?,
    val pkg: AdminPackage?, val upgradeNeeded: Boolean, val upgradeMessage: String?, val backupFresh: Boolean, val backupMessage: String,
    val interrupted: AdminInterrupted?, val installing: Boolean, val job: AdminJob?,
) {
    val running: Boolean get() = installing || job?.state == "running"
    val canRestore: Boolean get() = interrupted != null && !running
    val canInstall: Boolean get() = oneButton && pkg != null && pkg.canInstall && pkg.problems.isEmpty() && !running
}

fun parseAdminUpdate(u: JSONObject?): AdminUpdate? {
    if (u == null) return null
    val p = u.optJSONObject("package")?.let { o ->
        AdminPackage(o.optString("version"), o.str("notes") ?: "", o.optInt("website_files"), o.optInt("job_files"), o.optInt("files_removed"),
            o.optJSONArray("kept").strings(), o.optJSONArray("problems").strings(), o.optBoolean("can_install"), o.str("summary") ?: "")
    }
    val db = u.optJSONObject("database")
    val backup = u.optJSONObject("backup")
    return AdminUpdate(
        u.optString("installed_version"), u.optString("source"), u.optBoolean("one_button"), u.str("available_version"), u.str("available_notes") ?: "", u.str("last_checked"),
        p, db?.optBoolean("upgrade_needed") == true, db?.str("message"), backup?.optBoolean("fresh") == true, backup?.str("message") ?: "",
        u.optJSONObject("interrupted")?.let { AdminInterrupted(it.optString("from"), it.optString("to"), it.optString("at")) },
        u.optBoolean("installing"),
        u.optJSONObject("job")?.let { AdminJob(it.optString("state"), it.optString("step"), it.optString("from"), it.optString("to"), it.str("finished_at"), it.str("message") ?: "") },
    )
}

/**
 * An install or a restore this phone started: which step, the version, and when. This is all that
 * is kept on the phone about administration (no answer of the server's, nothing secret), so that
 * after a lost connection or a closed app the screen can say how it ended.
 */
data class UpdateStarted(val step: String, val version: String, val at: Long, val owner: Int) {
    fun toJson(): String = JSONObject().put("step", step).put("version", version).put("at", at).put("owner", owner).toString()

    companion object {
        fun parse(stored: String, owner: Int): UpdateStarted? = try {
            if (stored.isEmpty()) null else JSONObject(stored).let { o ->
                UpdateStarted(o.optString("step"), o.optString("version"), o.optLong("at"), o.optInt("owner")).takeIf { it.owner == owner && owner > 0 && it.step in setOf("install", "restore") }
            }
        } catch (e: Exception) { null }
    }
}

/** What to say about what this phone started, given the server's status now. */
sealed class UpdateReport {
    /** Still going: keep the progress screen and ask again. */
    object Running : UpdateReport()
    /** It ended. [ok]: it worked. [canRestore]: the previous files can be put back. */
    data class Ended(val ok: Boolean, val message: String, val canRestore: Boolean) : UpdateReport()
}

/** An install or restore as it was confirmed: the step, and for an install the version named in the question and the backup tick. */
data class ConfirmedStep(val step: String, val version: String, val haveBackup: Boolean)

object UpdateRules {

    const val POLL_EVERY_MS = 5_000L
    const val POLL_FOR_MS = 600_000L

    const val LOST_CONNECTION = "The connection was lost while the server was working. The install carries on by itself on the server and was not sent again. " +
        "The app is asking the server how it is going."
    const val STILL_UNKNOWN = "The app could not find out in 10 minutes how it ended. It carries on by itself on the server. " +
        "Open Software update again later: it reads the result and says what happened."
    const val INSTALLING = "Installing. This can take a few minutes, and the website is unavailable for a short time while files are replaced. " +
        "It finishes on the server even if the connection is lost or the app is closed; this screen then says what happened."
    const val RESTORING = "Putting the previous files back. This can take a few minutes. It finishes on the server even if the connection is lost or the app is closed."
    const val BACKUP_TICK = "There is a backup of the database from today"
    const val BACKUP_MISSING = "Tick “$BACKUP_TICK” first. Nothing was changed."
    const val APPS_NOTE = "After a server update, the phone and Mac apps may need their own update."
    const val CHECKING = "Checking…"
    const val DOWNLOADING = "Downloading and checking… this can take a minute"

    /** What is said once as a check or a download starts ([busy]: the step being sent); null for the other steps, which say their own. */
    fun simpleWait(busy: String?): String? = when (busy) { "check" -> "Checking for a new version…"; "download" -> DOWNLOADING; else -> null }

    /** A job's "finished_at" (ISO 8601 with an offset) in milliseconds, or null. */
    fun finishedAtMs(job: AdminJob?): Long? = try { job?.finishedAt?.let { java.time.OffsetDateTime.parse(it).toInstant().toEpochMilli() } } catch (e: Exception) { null }

    /** The server's last job is the one [started] began (not an older one that ended before it). */
    private fun jobIsThis(started: UpdateStarted, job: AdminJob?): Boolean {
        if (job == null || job.step != started.step) return false
        if (started.step == "install" && job.to.isNotEmpty() && started.version.isNotEmpty() && job.to != started.version) return false
        val ended = finishedAtMs(job) ?: return true
        return ended >= started.at - 60_000
    }

    /**
     * How what this phone started stands now (asked while it runs, after a lost connection, and on
     * coming back to the screen after the app was closed).
     */
    fun report(started: UpdateStarted, u: AdminUpdate): UpdateReport {
        if (u.running) return UpdateReport.Running
        val job = u.job?.takeIf { jobIsThis(started, it) }
        if (started.step == "restore") return when {
            job?.state == "restored" -> UpdateReport.Ended(true, job.message.ifEmpty { "The previous files were put back." }, false)
            job != null -> UpdateReport.Ended(false, job.message.ifEmpty { "The previous files could not be put back." }, u.interrupted != null)
            u.interrupted == null -> UpdateReport.Ended(true, "The previous files are back: nothing is waiting to be put back. The server is version ${u.installed}.", false)
            else -> UpdateReport.Ended(false, "The previous files have not been put back yet. Nothing more was changed.", true)
        }
        return when {
            job?.state == "done" -> UpdateReport.Ended(true, job.message.ifEmpty { "Updated to version ${u.installed}." }, false)
            job != null -> UpdateReport.Ended(false, job.message.ifEmpty { "The install did not finish." }, u.interrupted != null)
            started.version.isNotEmpty() && u.installed == started.version -> UpdateReport.Ended(true, "Updated: the server is now version ${u.installed}.", false)
            u.interrupted != null -> UpdateReport.Ended(false, "The install of version ${started.version} was cut off part way. Put the previous files back, then try again.", true)
            else -> UpdateReport.Ended(false, "The install of version ${started.version} did not happen: the server is still version ${u.installed} and no install is running. " +
                "Nothing was changed. Check what is shown below, then try again.", false)
        }
    }

    /** What the administrator said yes to: fixed at that moment, and sent as it is after the proof of identity. */
    fun confirmedStep(step: String, version: String, haveBackup: Boolean): ConfirmedStep =
        ConfirmedStep(step, if (step == "install") version.trim() else "", step == "install" && haveBackup)

    /** The request for a confirmed install or restore: an install names the version that was confirmed. */
    fun stepBody(c: ConfirmedStep): JSONObject {
        val body = JSONObject().put("step", c.step).put("confirm", true)
        if (c.step == "install") body.put("have_backup", c.haveBackup).put("version", c.version)
        return body
    }

    /** Whether to keep asking: the 10 minutes since [startedPollingAt] are not over. */
    fun keepPolling(startedPollingAt: Long, now: Long): Boolean = now - startedPollingAt < POLL_FOR_MS

    /** [a] is a newer version than [b] ("4.45.0" against "4.44.1"), number by number. */
    fun newer(a: String?, b: String?): Boolean {
        val x = a.orEmpty().split('.', '-', ' ').mapNotNull { it.toIntOrNull() }
        val y = b.orEmpty().split('.', '-', ' ').mapNotNull { it.toIntOrNull() }
        if (x.isEmpty() || y.isEmpty()) return false
        for (i in 0 until maxOf(x.size, y.size)) {
            val p = x.getOrElse(i) { 0 }; val q = y.getOrElse(i) { 0 }
            if (p != q) return p > q
        }
        return false
    }

    /** The plain note about the apps, with both versions when the server's is known. */
    fun appsNote(appVersion: String, serverVersion: String?): String = when {
        serverVersion.isNullOrBlank() -> "$APPS_NOTE This app is version $appVersion."
        newer(serverVersion, appVersion) -> "$APPS_NOTE The server is version $serverVersion and this app is version $appVersion: update this app from where you installed it."
        else -> "$APPS_NOTE The server is version $serverVersion and this app is version $appVersion, so this app needs no update now."
    }

    fun installTitle(version: String): String = "Install version $version?"
    fun installYes(version: String): String = "Install version $version"
    fun installText(pkg: AdminPackage, from: String): String = listOf(
        "The server goes from version $from to version ${pkg.version}.", pkg.summary,
        "The website and the apps are unavailable for a short time while files are replaced. You are asked to confirm it is you first.",
    ).filter { it.isNotBlank() }.joinToString(" ")

    fun restoreTitle(i: AdminInterrupted): String = "Put the files of version ${i.from.ifEmpty { "before the update" }} back?"
    fun restoreText(i: AdminInterrupted): String = "The install of version ${i.to.ifEmpty { "the update" }} was cut off part way" +
        (if (i.at.isNotEmpty()) " (${i.at})" else "") + ". This puts the files of version ${i.from.ifEmpty { "before it" }} back as they were. You are asked to confirm it is you first."
    const val RESTORE_YES = "Put the previous files back"
}
