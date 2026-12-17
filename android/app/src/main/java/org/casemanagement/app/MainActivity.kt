package org.casemanagement.app

import android.content.Intent
import android.os.Bundle
import android.view.WindowManager
import androidx.activity.compose.setContent
import androidx.activity.enableEdgeToEdge
import androidx.fragment.app.FragmentActivity
import androidx.lifecycle.lifecycleScope
import kotlinx.coroutines.launch
import org.casemanagement.app.ui.CmsTheme
import org.casemanagement.app.ui.RootScreen

// A FragmentActivity, so the phone's own lock (BiometricPrompt) can be asked for.
class MainActivity : FragmentActivity() {
    private val api get() = (application as CmsApp).api
    private val lock get() = (application as CmsApp).lock

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        // Client records never show in the recent-apps preview or in screenshots taken by other apps.
        window.setFlags(WindowManager.LayoutParams.FLAG_SECURE, WindowManager.LayoutParams.FLAG_SECURE)
        enableEdgeToEdge()
        // 4.39.0: a Microsoft sign-in still waiting when the app was stopped, then a callback that
        // started this screen (one already used is ignored: its sign-in is no longer waiting).
        MicrosoftSignIn.restore(savedInstanceState)
        receive(intent)
        setContent { CmsTheme { RootScreen(api, lock) } }
    }

    // 4.39.0: the website's answer to Sign in with Microsoft, forwarded by MicrosoftCallbackActivity.
    override fun onNewIntent(intent: Intent) {
        super.onNewIntent(intent)
        setIntent(intent)
        receive(intent)
    }

    private fun receive(intent: Intent?) {
        // 4.45.0: a launcher shortcut or a tapped reminder asks for a screen; it opens only once the app is
        // signed in and unlocked (RootScreen). Read once: a turned phone does not go there again.
        if (intent?.action == AppDestinations.ACTION_OPEN) {
            AppDestinations.request(intent.getStringExtra(AppDestinations.EXTRA))
            intent.getStringExtra(AppDestinations.EXTRA)?.let { AppDestinations.used(this, it) }
            intent.removeExtra(AppDestinations.EXTRA)
            return
        }
        if (intent?.action != Intent.ACTION_VIEW) return
        intent.data?.let { MicrosoftSignIn.received(api, it.toString()) }
    }

    override fun onSaveInstanceState(outState: Bundle) {
        super.onSaveInstanceState(outState)
        MicrosoftSignIn.save(outState)
    }

    // 4.34.0: the app lock counts the time away, and locks again before anything is drawn on return.
    override fun onStart() {
        super.onStart()
        // 4.45.0: news of a session recording is said on the open screen while the app is in front, by a notification otherwise.
        AppFront.started = true
        // Recordings past their 30 days go at each return too, not only when the app starts.
        api.purgeOldRecordings()
        lock.cameBack(api.isSignedIn || api.reauthRequired)
    }

    // 4.34.0: a prompt that was up when the screen is made again (rotation, text size, dark mode)
    // is closed here and opens again on the new screen, so Unlock never stops working.
    override fun onDestroy() {
        lock.activityGone()
        super.onDestroy()
    }

    override fun onStop() {
        super.onStop()
        if (!isChangingConfigurations) { AppFront.started = false; AppFront.left++ }
        if (!isChangingConfigurations) lock.wentAway()
        if (!isChangingConfigurations && MicrosoftSignIn.pending != null) MicrosoftSignIn.leftApp = true
    }

    override fun onResume() {
        super.onResume()
        // 4.39.0: this screen shows again only once the Custom Tab is closed (it sits above it in this
        // task, so going to Authenticator and back, by the icon or Recents, returns to the tab). With no
        // answer by then it is a cancel. A callback is always delivered (onNewIntent) before this.
        MicrosoftSignIn.cameBackWithoutAnswer()
        if (api.isSignedIn || api.reauthRequired) { lock.promptIfNeeded(this); if (!lock.locked) lock.warnIfNoScreenLock(this) }
        // Coming back to the app retries anything written without a signal.
        lifecycleScope.launch { api.flushQueue(); api.flushSignatures() }
    }
}
