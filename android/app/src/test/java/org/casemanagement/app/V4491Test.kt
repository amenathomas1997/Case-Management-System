package org.casemanagement.app

import com.google.zxing.BarcodeFormat
import com.google.zxing.qrcode.QRCodeWriter
import org.casemanagement.app.ui.CAMERA_NOT_ALLOWED
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import java.io.File
import java.nio.ByteBuffer

/**
 * 4.49.1: the equipment label scanner (the iPhone's rule and words), and the server's warning shown
 * with the five older AI drafts. Made-up addresses only. The camera itself needs a phone: what is
 * tested here is everything from a picture's grey values to what the app says and opens.
 */
class V4491Test {
    private val main = File("src/main/java/org/casemanagement/app")
    private fun source(name: String): String = File(main, name).readText()
    private fun code(name: String): String = source(name).lines().filterNot { it.trim().startsWith("//") || it.trim().startsWith("*") || it.trim().startsWith("/*") }.joinToString("\n")

    /* ---------------- the label rule (the cases of the iPhone's test) ---------------- */

    @Test fun anEquipmentLabelIsAnAddressOfTheEquipmentPageWithOneNumber() {
        assertEquals(42, PageRules.scanId("https://cms.example/equipment.php?scan=42"))
        assertEquals(7, PageRules.scanId(" http://old.example/cms/equipment.php?scan=7\n"))
        assertEquals(42, PageRules.scanId("https://cms.example/equipment.php?scan=42&x=1"))
        assertEquals(42, PageRules.scanId("HTTPS://cms.example/equipment.php?x=1&scan=42#top"))
        for (not in listOf(
            "https://cms.example/equipment.php?scan=", "https://cms.example/equipment.php?scan=4a",
            "https://cms.example/equipment.php?scan=-4", "https://cms.example/equipment.php?scan=0",
            "https://cms.example/equipment.php?scan=1&scan=2", "https://cms.example/equipment.php?id=42",
            "https://cms.example/equipment.php?scan=1234567890",
            "https://cms.example/other.php?scan=42", "https://cms.example/notequipment.php?scan=42",
            "https://cms.example/equipment.php/x?scan=42",
            "javascript:equipment.php?scan=42", "equipment.php?scan=42", "42", "", "WIFI:S:net;T:WPA;P:x;;",
            "https://cms.example/equipment.php", "https://cms.example/equipment.php?scan", "https://cms.example/equipment.php?scan=+4",
            "https://cms.example/equipment.php?scan=%zz", "ftp://cms.example/equipment.php?scan=42", "https:equipment.php?scan=42",
            "https://cms.example/equipment.php?scan=４２",
        )) assertNull(not, PageRules.scanId(not))
        // The most a label's number can be: nine digits.
        assertEquals(123456789, PageRules.scanId("https://cms.example/equipment.php?scan=123456789"))
        // A value written with percent signs is the same value.
        assertEquals(42, PageRules.scanId("https://cms.example/equipment%2Ephp?scan=%34%32"))
    }

    /* ---------------- what one open scanner says and does ---------------- */

    @Test fun aCodeThatIsNotALabelIsSaidOnceAndALabelEndsTheScan() {
        val reader = LabelReader()
        // The camera sees the same code in many pictures: it is said once.
        assertEquals(LabelRead.NotALabel, reader.read("WIFI:S:net;T:WPA;P:x;;"))
        repeat(30) { assertEquals(LabelRead.Nothing, reader.read("WIFI:S:net;T:WPA;P:x;;")) }
        // Another code that is not a label is said, once.
        assertEquals(LabelRead.NotALabel, reader.read("https://cms.example/other.php?scan=42"))
        assertEquals(LabelRead.Nothing, reader.read("https://cms.example/other.php?scan=42"))
        // A label: its item, once; nothing after it (the scanner is closing).
        assertEquals(LabelRead.Item(42), reader.read("https://cms.example/equipment.php?scan=42"))
        assertEquals(LabelRead.Nothing, reader.read("https://cms.example/equipment.php?scan=42"))
        assertEquals(LabelRead.Nothing, reader.read("https://cms.example/equipment.php?scan=43"))
        assertEquals(LabelRead.Nothing, reader.read("WIFI:S:other;;"))
        // A label is read at once by a scanner that has seen nothing else.
        assertEquals(LabelRead.Item(7), LabelReader().read("http://old.example/cms/equipment.php?scan=7"))
    }

    @Test fun theCameraIsAskedForOnlyWhenTheButtonIsPressedAndARefusalIsSaidInWords() {
        // No camera on the device: said, never asked.
        assertEquals(ScanStep.Refuse(PageRules.SCAN_NOT_SUPPORTED), LabelScan.pressed(hasCamera = false, allowed = false))
        assertEquals(ScanStep.Refuse(PageRules.SCAN_NOT_SUPPORTED), LabelScan.pressed(hasCamera = false, allowed = true))
        // Allowed already: the scanner opens. Not yet: the phone asks.
        assertEquals(ScanStep.Open, LabelScan.pressed(hasCamera = true, allowed = true))
        assertEquals(ScanStep.Ask, LabelScan.pressed(hasCamera = true, allowed = false))
        // The answer: yes opens it; no (or refused for good, which answers no without asking) says why and what to do.
        assertEquals(ScanStep.Open, LabelScan.answered(true))
        assertEquals(ScanStep.Refuse(PageRules.SCAN_NO_CAMERA), LabelScan.answered(false))
        // The scanner's own screen says the same when it cannot run.
        assertNull(LabelScan.problem(hasCamera = true, allowed = true))
        assertEquals(PageRules.SCAN_NO_CAMERA, LabelScan.problem(hasCamera = true, allowed = false))
        assertEquals(PageRules.SCAN_NOT_SUPPORTED, LabelScan.problem(hasCamera = false, allowed = true))
        assertEquals(PageRules.SCAN_NOT_SUPPORTED, LabelScan.CAMERA_FAILED)
    }

    @Test fun theScannersWordsAreTheIPhones() {
        assertEquals("Scan an equipment label", PageRules.SCAN_BUTTON)
        assertEquals("Scan an equipment label", PageRules.SCAN_TITLE)
        assertEquals("Point the camera at the QR code on the item's label. The item opens as soon as the label is read.", PageRules.SCAN_HELP)
        assertEquals("Label read: opening the item.", PageRules.SCAN_READ)
        assertEquals("That code is not one of this system's equipment labels. Point the camera at the QR code printed on the item's label.", PageRules.SCAN_NOT_A_LABEL)
        // The iPhone's sentence, with "the phone's Settings" as this app says it everywhere.
        assertEquals("The app may not use the camera, so it cannot read a label. Allow the camera for this app in the phone's Settings, or open the Equipment page and choose the item there.", PageRules.SCAN_NO_CAMERA)
        assertEquals("This device cannot read a label with its camera. Open the Equipment page and choose the item there.", PageRules.SCAN_NOT_SUPPORTED)
        assertEquals("Open the Equipment page instead", PageRules.EQUIPMENT_PAGE_INSTEAD)
        assertEquals("Camera, looking for a label", PageRules.SCAN_CAMERA)
        // Every sentence but the Settings one is the iPhone's, letter for letter.
        val ios = File("../../ios/Sources/AdminModel.swift").readText()
        for (words in listOf(PageRules.SCAN_BUTTON, PageRules.SCAN_HELP, PageRules.SCAN_READ, PageRules.SCAN_NOT_A_LABEL, PageRules.SCAN_NOT_SUPPORTED, PageRules.EQUIPMENT_PAGE_INSTEAD))
            assertTrue(words, ios.contains("\"$words\""))
        assertTrue(ios.contains("\"" + PageRules.SCAN_NO_CAMERA.replace("the phone's Settings", "Settings") + "\""))
        assertTrue(File("../../ios/Sources/WebsitePages.swift").readText().contains(".accessibilityLabel(\"${PageRules.SCAN_CAMERA}\")"))
    }

    /* ---------------- from a picture to the text of its code ---------------- */

    /** A QR code drawn as a camera's grey picture: [scale] pixels a module, a white margin, rows [stride] bytes apart. */
    private fun picture(text: String, scale: Int = 6, stride: Int = 0): Pair<ByteBuffer, IntArray> {
        val code = QRCodeWriter().encode(text, BarcodeFormat.QR_CODE, 0, 0)
        val width = code.width * scale
        val height = code.height * scale
        val rowStride = if (stride > 0) stride else width
        val bytes = ByteArray(rowStride * height) { 0x55 }   // what lies between the rows is not picture
        for (y in 0 until height) for (x in 0 until width) bytes[y * rowStride + x] = (if (code.get(x / scale, y / scale)) 20 else 235).toByte()
        return ByteBuffer.wrap(bytes) to intArrayOf(rowStride, width, height)
    }

    @Test fun aLabelInACamerasPictureIsReadOnThePhone() {
        val label = "https://cms.example/equipment.php?scan=42"
        // Rows packed, and rows further apart than the picture is wide (as many cameras send them).
        for (stride in listOf(0, 512)) {
            val (plane, size) = picture(label, stride = stride)
            val (rowStride, width, height) = size
            assertTrue(rowStride >= width)
            val grey = LabelDecoder.rows(plane, rowStride, width, height)
            assertEquals(width * height, grey!!.size)
            assertEquals(label, LabelDecoder.decode(grey, width, height))
            // The text goes through the same rule as any code: only the item's number comes out.
            assertEquals(LabelRead.Item(42), LabelReader().read(LabelDecoder.decode(grey, width, height)!!))
            // Reading the plane does not move it (the camera's own buffer is left as it was).
            assertEquals(0, plane.position())
        }
        // A camera's last row may stop at the picture's width, short of the full stride.
        val (plane, size) = picture(label, stride = 512)
        val short = ByteBuffer.wrap(plane.array(), 0, size[0] * (size[2] - 1) + size[1])
        assertEquals(label, LabelDecoder.decode(LabelDecoder.rows(short, size[0], size[1], size[2]), size[1], size[2]))
    }

    @Test fun aPictureWithNoCodeOrABrokenOneIsNothing() {
        // A blank wall, and noise.
        assertNull(LabelDecoder.decode(ByteArray(320 * 240) { 128.toByte() }, 320, 240))
        assertNull(LabelDecoder.decode(ByteArray(320 * 240) { (it * 31 % 251).toByte() }, 320, 240))
        // Sizes that do not fit are refused, never read past the end.
        assertNull(LabelDecoder.decode(ByteArray(10), 320, 240)); assertNull(LabelDecoder.decode(null, 320, 240)); assertNull(LabelDecoder.decode(ByteArray(0), 0, 0))
        assertNull(LabelDecoder.rows(ByteBuffer.allocate(100), 20, 30, 5))   // rows closer than the width
        assertNull(LabelDecoder.rows(ByteBuffer.allocate(100), 20, 20, 6))   // more rows than the plane holds
        assertNull(LabelDecoder.rows(ByteBuffer.allocate(0), 0, 0, 0))
        // Another kind of QR text is read as text and then refused by the rule.
        val (plane, size) = picture("WIFI:S:net;T:WPA;P:x;;")
        val text = LabelDecoder.decode(LabelDecoder.rows(plane, size[0], size[1], size[2]), size[1], size[2])
        assertEquals("WIFI:S:net;T:WPA;P:x;;", text)
        assertEquals(LabelRead.NotALabel, LabelReader().read(text!!))
    }

    /* ---------------- the screens, the manifest and the libraries ---------------- */

    @Test fun theScannerIsOnTheEquipmentScreenAndKeepsNothing() {
        val equipment = code("ui/EquipmentScreen.kt")
        // The same place and conditions as the iPhone: first of the website's equipment pages, server 4.49 and the equipment permission.
        assertTrue(equipment.contains("if (pagesOffered(api) && api.can(\"equipment\")) {\n                ScanLabelButton(nav)\n                PageOpenButton(nav, org.casemanagement.app.PageRules.EQUIPMENT_IMPORT, \"equipment_import\")"))
        val root = code("ui/RootScreen.kt")
        assertTrue(root.contains("composable(org.casemanagement.app.LabelScan.ROUTE) { LabelScanScreen(nav) }"))
        assertTrue(root.contains("org.casemanagement.app.LabelScan.ROUTE to org.casemanagement.app.PageRules.SCAN_TITLE"))
        val screen = code("ui/LabelScanScreen.kt")
        // The camera is asked for by the button, and nowhere else in this file.
        assertEquals(1, Regex("permission\\.launch\\(Manifest\\.permission\\.CAMERA\\)").findAll(screen).count())
        assertTrue(screen.contains("take(LabelScan.pressed(hasCamera, cameraAllowed(context)))"))
        assertTrue(screen.contains("take(LabelScan.answered(granted))"))
        // A refusal: said once, shown under the button as one stop, with the Equipment page offered.
        assertTrue(screen.contains("is ScanStep.Refuse -> { problem = step.why; announce(view, step.why) }"))
        assertTrue(screen.contains("Text(why, modifier = Modifier.oneStopWith(why))\n        PageOpenButton(nav, PageRules.EQUIPMENT_PAGE_INSTEAD, \"equipment\")"))
        // A label: said once, the scanner leaves the back stack, and the item opens as the website shows a scanned item.
        assertEquals(1, Regex("announce\\(view, PageRules\\.SCAN_READ\\)").findAll(screen).count())
        assertTrue(screen.contains("leaveFor(pageRoute(\"equipment\", mapOf(\"scan\" to read.id.toString())))"))
        assertTrue(screen.contains("nav.navigate(route) { popUpTo(LabelScan.ROUTE) { inclusive = true } }"))
        assertTrue(screen.contains("LabelRead.NotALabel -> { refused = PageRules.SCAN_NOT_A_LABEL; announce(view, PageRules.SCAN_NOT_A_LABEL) }"))
        // No camera under the app lock or once a label was read; it is let go when the screen is left.
        assertTrue(screen.contains("if (!locked && !opening) LabelCamera("))
        assertTrue(screen.contains("provider?.unbind(*bound)")); assertTrue(screen.contains("cameras.bindToLifecycle(owner, which, shown, looked)"))
        assertTrue(screen.contains("finally { image.close() }"))
        // One plain stop for the camera's picture; the view under it is no stop.
        assertTrue(screen.contains(".semantics { contentDescription = PageRules.SCAN_CAMERA }"))
        assertTrue(screen.contains("importantForAccessibility = View.IMPORTANT_FOR_ACCESSIBILITY_NO_HIDE_DESCENDANTS"))
        // Nothing of a code or a picture is kept, logged, copied or sent, and no address is opened.
        for (file in listOf("ui/LabelScanScreen.kt", "LabelScan.kt")) for (never in listOf("Log.", "println(", "api.call", "api.page", "Intent(", "Uri.parse", "openUri", "File(", "SharedPreferences",
            "rememberDraft", "DraftStore", "SecureStore", "ClipboardManager", "setPrimaryClip", "ImageCapture", "VideoCapture", "toBitmap", "http://", "https://"))
            assertFalse("$file: $never", code(file).contains(never))
        // QR codes only, read by ZXing's core: no other kind of code, no Google service.
        val rules = code("LabelScan.kt")
        assertTrue(rules.contains("QRCodeReader().decode(")); assertFalse(rules.contains("MultiFormatReader"))
    }

    @Test fun theCameraPermissionLeavesNoDeviceOutAndTheLibrariesAreOpen() {
        val manifest = File("src/main/AndroidManifest.xml").readText()
        assertTrue(manifest.contains("<uses-permission android:name=\"android.permission.CAMERA\" />"))
        for (feature in listOf("android.hardware.camera.any", "android.hardware.camera", "android.hardware.camera.autofocus"))
            assertTrue(feature, manifest.contains("<uses-feature android:name=\"$feature\" android:required=\"false\" />"))
        val gradle = File("build.gradle.kts").readText()
        for (lib in listOf("androidx.camera:camera-camera2:", "androidx.camera:camera-lifecycle:", "androidx.camera:camera-view:", "com.google.zxing:core:"))
            assertEquals(lib, 1, Regex("implementation\\(\"" + Regex.escape(lib) + "[0-9.]+\"\\)").findAll(gradle).count())
        for (never in listOf("mlkit", "play-services", "com.google.android.gms", "camera-mlkit", "zxing-android-embedded", "com.journeyapps"))
            assertFalse(never, gradle.lowercase().contains(never))
    }

    @Test fun takeAPhotoAsksForTheCameraNowThatTheAppHasThePermission() {
        // Android refuses to open the camera app for an app that names the camera permission and has not been allowed it.
        val pick = code("ui/PhotoPick.kt")
        assertTrue(pick.contains("if (cameraAllowed(context)) open()"))
        assertTrue(pick.contains("askCamera.launch(android.Manifest.permission.CAMERA)"))
        assertTrue(pick.contains("if (granted) open() else onError(CAMERA_NOT_ALLOWED)"))
        assertEquals("The app may not use the camera, so it cannot take a photo. Allow the camera for this app in the phone's Settings, or choose from the photo library or choose a file instead.", CAMERA_NOT_ALLOWED)
    }

    /* ---------------- the warning with the five older AI drafts ---------------- */

    private val warning = "The draft still uses he, her: change it to \"the client\" or \"the clinician\" before saving."

    @Test fun formatWithAiTakesItsWarningFromTheServersSentence() {
        val sentence = "Formatted as SOAP — review each section, then save. Text left in the narrative box is saved after the sections under \"Narrative\" — clear that box if the sections already cover it."
        // No `warning` in this reply: it is the end of the sentence, from "The draft still uses ".
        val r = JSONObject().put("ok", true).put("format", "SOAP").put("message", "$sentence $warning")
        assertEquals(warning, Casework.formatWarning(r.optString("message"), r))
        // Said once: the sentence already holds it.
        assertEquals("$sentence $warning", Casework.said(r.optString("message"), r))
        // No warning: nothing shown, the sentence as it is.
        val plain = JSONObject().put("message", sentence)
        assertNull(Casework.formatWarning(sentence, plain)); assertEquals(sentence, Casework.said(sentence, plain))
        assertNull(Casework.formatWarning(null, JSONObject()))
        // A later server that sends `warning`: believed first, and added to what is said only when the sentence lacks it.
        val later = JSONObject().put("message", sentence).put("warning", " $warning ")
        assertEquals(warning, Casework.formatWarning(sentence, later)); assertEquals("$sentence $warning", Casework.said(sentence, later))
        val both = JSONObject().put("message", "$sentence $warning").put("warning", warning)
        assertEquals(warning, Casework.formatWarning("$sentence $warning", both)); assertEquals("$sentence $warning", Casework.said("$sentence $warning", both))
        assertEquals("The draft still uses ", Casework.WARNING_START)
        // The server's own sentence starts that way (inc/ai.php), for a note and for a document.
        assertTrue(File("../../public/inc/ai.php").readText().contains("return 'The draft still uses ' . implode(', ', \$words)"))
    }

    @Test fun theFiveOlderDraftsShowTheServersWarningAndSayItOnce() {
        val note = code("ui/ClientsScreen.kt")
        // Clean up with AI: above the Note box; said once in the result's notice; gone with "Restore my original text".
        assertTrue(note.contains("cleanupWarning?.let { Text(it) }\n            Field(\"Note\", body,"))
        assertTrue(note.contains("cleanupWarning = org.casemanagement.app.Casework.warning(r)\n                                notice = org.casemanagement.app.Casework.withWarning(\"Note cleaned up. Review it before saving. Restore my original text puts back what you wrote.\", r)"))
        assertTrue(note.contains("SecondaryButton(\"Restore my original text\") { body = o; original = null; cleanupWarning = null; notice = \"Your original text is back.\" }"))
        // Format with AI: at the top of the sections; said once (in the server's sentence); gone with "Restore my sections" and the generator.
        assertTrue(note.contains("formatWarning?.let { Text(it) }\n            sectionsBefore?.let { old -> SecondaryButton(\"Restore my sections\") { sections = old; sectionsBefore = null; formatWarning = null; notice = \"Your sections are back.\" } }"))
        assertTrue(note.contains("formatWarning = org.casemanagement.app.Casework.formatWarning(sentence, r)\n                        notice = org.casemanagement.app.Casework.said(sentence, r)"))
        assertEquals(3, Regex("formatWarning = null").findAll(note).count())   // the note read again, Restore my sections, the generator
        assertEquals(2, Regex("cleanupWarning = null").findAll(note).count())  // the note read again, Restore my original text
        // The case summary: above the Summary box, after the "incomplete" line.
        val ai = code("ui/AiScreens.kt")
        assertTrue(ai.contains("Announce(org.casemanagement.app.Casework.withWarning(\"Result ready. The AI never saves on its own.\", r), key = resultText)"))
        assertTrue(Regex("if \\(r\\.optBoolean\\(\"truncated\"\\)\\) ErrorText\\(\"This summary is incomplete[^\\n]*\\n\\s*org\\.casemanagement\\.app\\.Casework\\.warning\\(r\\)\\?\\.let \\{ Text\\(it\\) \\}\\n\\s*Field\\(\"Summary\", draft,").containsMatchIn(ai))
        // The report: the message's warning above "Personal message", the sections' above "Barriers"; each said once in the notice.
        val report = code("ui/TrackScreen.kt")
        assertTrue(report.contains("introWarning?.let { Text(it) }\n        Field(\"Personal message\", intro,"))
        assertTrue(report.contains("sectionsWarning?.let { Text(it) }\n        Field(\"Barriers\", barriers,"))
        assertTrue(report.contains("introWarning = org.casemanagement.app.Casework.warning(r)"))
        assertTrue(Regex("r\\.str\\(\"placeholder_warning\"\\),\\s*introWarning\\)\\.joinToString\\(\" \"\\)").containsMatchIn(report))
        assertTrue(report.contains("sectionsWarning = org.casemanagement.app.Casework.warning(r)\n                notice = org.casemanagement.app.Casework.withWarning(\"Barriers and recommendations drafted below what you wrote. Review them before sending.\""))
        // The device justification: the end of the one notice under the box, no stop of its own.
        val device = code("ui/ProcurementScreens.kt")
        assertTrue(device.contains("notice = listOfNotNull(justificationNotice(r), placeholderNote(why), org.casemanagement.app.Casework.warning(r)).joinToString(\" \")"))
        assertFalse(device.contains("Casework.warning(r)?.let { Text(it) }"))
        // What is said with a warning, and without one.
        val r = JSONObject().put("text", "Draft.").put("warning", warning)
        assertEquals("Note cleaned up. $warning", Casework.withWarning("Note cleaned up.", r))
        assertEquals("Note cleaned up.", Casework.withWarning("Note cleaned up.", JSONObject().put("warning", JSONObject.NULL)))
        assertNull(Casework.warning(JSONObject().put("warning", "  ")))
    }
}
