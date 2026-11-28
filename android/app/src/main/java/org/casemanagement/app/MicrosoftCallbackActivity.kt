package org.casemanagement.app

import android.app.Activity
import android.content.Intent
import android.os.Bundle

/**
 * 4.39.0: receives <app id>://sso from the browser and hands it to the app's main screen, then
 * closes (as AppAuth's RedirectUriReceiverActivity). NEW_TASK finds the app's own task when the
 * default browser (its own task) sends it; CLEAR_TOP closes the Custom Tab above the main screen;
 * SINGLE_TOP delivers it to that screen's onNewIntent instead of opening a second one.
 */
class MicrosoftCallbackActivity : Activity() {
    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        intent?.data?.let { data ->
            startActivity(Intent(this, MainActivity::class.java).setAction(Intent.ACTION_VIEW).setData(data)
                .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_CLEAR_TOP or Intent.FLAG_ACTIVITY_SINGLE_TOP))
        }
        finish()
    }
}
