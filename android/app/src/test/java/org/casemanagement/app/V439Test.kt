package org.casemanagement.app

import org.casemanagement.app.ui.MICROSOFT_LINE
import org.casemanagement.app.ui.microsoftButtonShown
import org.casemanagement.app.ui.microsoftLine
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import java.io.File

/** 4.39.0: Sign in with Microsoft: the PKCE pair, the start address and the callback check. */
class V439Test {
    private val scheme = "org.example.cms"
    private val state = "0123456789abcdef0123456789abcdef"
    private val code = "a".repeat(64)
    private val pending = MicrosoftSignIn.Pending("v".repeat(64), state, "")

    @Test fun verifierIsSixtyFourUnreservedCharacters() {
        repeat(50) {
            val v = MicrosoftSignIn.newVerifier()
            assertEquals(64, v.length)
            assertTrue(v, Regex("^[A-Za-z0-9._~-]{64}$").matches(v))
        }
        assertFalse(MicrosoftSignIn.newVerifier() == MicrosoftSignIn.newVerifier())
    }

    @Test fun challengeIsRfc7636AppendixB() {
        // RFC 7636 appendix B (the plan quoted a wrong ending; this is the RFC's value).
        assertEquals("E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM", MicrosoftSignIn.challenge("dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk"))
        val c = MicrosoftSignIn.challenge(MicrosoftSignIn.newVerifier())
        assertTrue(c, Regex("^[A-Za-z0-9_-]{43}$").matches(c))
    }

    @Test fun stateIsThirtyTwoHex() {
        val s = MicrosoftSignIn.newState()
        assertTrue(s, Regex("^[a-f0-9]{32}$").matches(s))
    }

    @Test fun startAddressIsTheWebsitesSsoPage() {
        val c = MicrosoftSignIn.challenge("dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk")
        assertEquals("https://cms.example.test/sso.php?start=1&app=org.example.cms&app_challenge=$c&app_state=$state",
            MicrosoftSignIn.startUrl("https://cms.example.test/api.php", "Org.Example.CMS", c, state))
        assertEquals("https://example.test/cms/sso.php?start=1&app=org.example.cms&app_challenge=$c&app_state=$state",
            MicrosoftSignIn.startUrl("https://example.test/cms/api.php", scheme, c, state))
        assertNull(MicrosoftSignIn.startUrl("not a url", scheme, c, state))
    }

    @Test fun callbackForThisSignInGivesTheCode() {
        assertEquals(code, MicrosoftSignIn.callbackCode("org.example.cms://sso?code=$code&state=$state", scheme, pending))
        assertEquals(code, MicrosoftSignIn.callbackCode("org.example.cms://sso?state=$state&code=$code", "Org.Example.Cms", pending))
    }

    @Test fun otherCallbacksAreIgnored() {
        // Wrong scheme, wrong host, wrong or missing state, no sign-in waiting, a code that is not one.
        assertNull(MicrosoftSignIn.callbackCode("org.other.app://sso?code=$code&state=$state", scheme, pending))
        assertNull(MicrosoftSignIn.callbackCode("https://sso?code=$code&state=$state", scheme, pending))
        assertNull(MicrosoftSignIn.callbackCode("org.example.cms://evil?code=$code&state=$state", scheme, pending))
        assertNull(MicrosoftSignIn.callbackCode("org.example.cms://sso.evil?code=$code&state=$state", scheme, pending))
        assertNull(MicrosoftSignIn.callbackCode("org.example.cms://sso?code=$code&state=ffffffffffffffffffffffffffffffff", scheme, pending))
        assertNull(MicrosoftSignIn.callbackCode("org.example.cms://sso?code=$code", scheme, pending))
        assertNull(MicrosoftSignIn.callbackCode("org.example.cms://sso?code=$code&state=$state", scheme, null))
        assertNull(MicrosoftSignIn.callbackCode("org.example.cms://sso?code=xyz&state=$state", scheme, pending))
        assertNull(MicrosoftSignIn.callbackCode("org.example.cms://sso?state=$state", scheme, pending))
        assertNull(MicrosoftSignIn.callbackCode("::not a uri", scheme, pending))
    }

    @Test fun buttonOnlyOnA439ServerAndTheOldLineOnlyWithoutIt() {
        val both = JSONObject("""{"ok":true,"microsoft":true,"microsoft_app":true}""")
        val old = JSONObject("""{"ok":true,"microsoft":true}""")
        assertTrue(microsoftButtonShown(both)); assertNull(microsoftLine(both))
        assertFalse(microsoftButtonShown(old)); assertEquals(MICROSOFT_LINE, microsoftLine(old))
        assertFalse(microsoftButtonShown(JSONObject("""{"ok":true,"microsoft":false}"""))); assertFalse(microsoftButtonShown(null))
    }

    @Test fun callbackGoesToATrampolineAndMainActivityKeepsItsLaunchMode() {
        val manifest = File("src/main/AndroidManifest.xml").readText()
        assertFalse("MainActivity keeps the standard launch mode", manifest.contains("launchMode"))
        val trampoline = manifest.substringAfter("android:name=\".MicrosoftCallbackActivity\"").substringBefore("</activity>")
        listOf("android:exported=\"true\"", "android:excludeFromRecents=\"true\"", "android:noHistory=\"true\"",
            "@android:style/Theme.NoDisplay", "android.intent.category.BROWSABLE", "android.intent.category.DEFAULT",
            "<data android:scheme=\"\${ssoScheme}\" android:host=\"sso\" />").forEach { assertTrue(it, trampoline.contains(it)) }
        val main = manifest.substringAfter("android:name=\".MainActivity\"").substringBefore("</activity>")
        assertFalse("only the trampoline takes the callback", main.contains("ssoScheme"))
        val code = File("src/main/java/org/casemanagement/app/MicrosoftCallbackActivity.kt").readText()
        assertTrue(code.contains("FLAG_ACTIVITY_CLEAR_TOP") && code.contains("FLAG_ACTIVITY_SINGLE_TOP") && code.contains("finish()"))
    }

    @Test fun buildRefusesAnAppIdTheWebsiteWouldRefuse() {
        val gradle = File("build.gradle.kts").readText()
        assertTrue(gradle.contains("manifestPlaceholders[\"ssoScheme\"] = ssoScheme"))
        assertTrue(gradle.contains("val ssoScheme = cms(\"appId\").lowercase()"))
        assertTrue(gradle.contains("Regex(\"^[a-z][a-z0-9-]*(\\\\.[a-z0-9-]+)+\$\")") && gradle.contains("ssoScheme.length > 100") && gradle.contains("GradleException"))
        // The server's pattern: the shipped default passes; an underscore, a single part or a digit first do not.
        val server = Regex("^[a-z][a-z0-9-]*(\\.[a-z0-9-]+)+$")
        assertTrue(server.matches("org.example.cms")); assertTrue(server.matches("org.example-agency.cms"))
        assertFalse(server.matches("org.example_agency.cms")); assertFalse(server.matches("cms")); assertFalse(server.matches("1org.example"))
    }

    @Test fun comingBackWithoutAnAnswerIsACancelOnlyAfterLeavingForTheBrowser() {
        MicrosoftSignIn.clear(); MicrosoftSignIn.focusButton = false
        MicrosoftSignIn.pending = pending
        // Resumed before the browser took over (or a rotation): nothing.
        MicrosoftSignIn.cameBackWithoutAnswer()
        assertEquals(pending, MicrosoftSignIn.pending); assertFalse(MicrosoftSignIn.focusButton)
        // Back from the browser with no answer: forgotten, focus to the button once.
        MicrosoftSignIn.leftApp = true
        MicrosoftSignIn.cameBackWithoutAnswer()
        assertNull(MicrosoftSignIn.pending); assertTrue(MicrosoftSignIn.focusButton)
        MicrosoftSignIn.focusButton = false
        MicrosoftSignIn.cameBackWithoutAnswer()
        assertFalse(MicrosoftSignIn.focusButton)
        // A callback after the cancel finds no sign-in waiting.
        assertNull(MicrosoftSignIn.callbackCode("org.example.cms://sso?code=$code&state=$state", scheme, MicrosoftSignIn.pending))
    }

    @Test fun ssoExchangeRefusalIsNotASessionEnding() {
        val api = File("src/main/java/org/casemanagement/app/Api.kt").readText()
        assertTrue(api.contains("action != \"sso_exchange\""))
    }
}
