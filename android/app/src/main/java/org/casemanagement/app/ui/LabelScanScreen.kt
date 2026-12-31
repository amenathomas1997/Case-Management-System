package org.casemanagement.app.ui

import android.Manifest
import android.content.ActivityNotFoundException
import android.content.pm.PackageManager
import android.util.Size
import android.view.View
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.contract.ActivityResultContracts
import androidx.camera.core.CameraSelector
import androidx.camera.core.ImageAnalysis
import androidx.camera.core.Preview
import androidx.camera.core.UseCase
import androidx.camera.core.resolutionselector.ResolutionSelector
import androidx.camera.core.resolutionselector.ResolutionStrategy
import androidx.camera.lifecycle.ProcessCameraProvider
import androidx.camera.view.PreviewView
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.aspectRatio
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalView
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import androidx.compose.ui.viewinterop.AndroidView
import androidx.core.content.ContextCompat
import androidx.navigation.NavHostController
import org.casemanagement.app.LabelDecoder
import org.casemanagement.app.LabelRead
import org.casemanagement.app.LabelReader
import org.casemanagement.app.LabelScan
import org.casemanagement.app.PageRules
import org.casemanagement.app.ScanStep
import java.util.concurrent.Executors

/*
 * 4.49.1: the equipment label scanner, as on the iPhone (the rules are in LabelScan.kt).
 *
 * "Scan an equipment label" on the Equipment screen asks for the camera only when it is pressed.
 * The scanner is a screen of its own: Back (in the title bar, as on every screen) leaves it, its
 * title is the heading, then one sentence of help, then the camera's picture, which is one plain
 * stop for a screen reader. The camera runs only while that screen is in front and the app is not
 * locked. The text of a QR code is read on this phone and only an item's number is taken from it:
 * nothing the camera sees is kept, logged or sent, and no address in a code is ever opened.
 */

/** The Equipment screen's button. A refusal is said once and stays under the button, with the Equipment page offered instead. */
@Composable
fun ScanLabelButton(nav: NavHostController) {
    val context = LocalContext.current
    val view = LocalView.current
    val hasCamera = remember { context.packageManager.hasSystemFeature(PackageManager.FEATURE_CAMERA_ANY) }
    var problem by rememberSaveable { mutableStateOf<String?>(null) }
    fun take(step: ScanStep, ask: () -> Unit) {
        when (step) {
            ScanStep.Open -> { problem = null; nav.navigate(LabelScan.ROUTE) { launchSingleTop = true } }
            ScanStep.Ask -> ask()
            is ScanStep.Refuse -> { problem = step.why; announce(view, step.why) }
        }
    }
    val permission = rememberLauncherForActivityResult(ActivityResultContracts.RequestPermission()) { granted ->
        take(LabelScan.answered(granted)) { }
    }
    SecondaryButton(PageRules.SCAN_BUTTON) {
        take(LabelScan.pressed(hasCamera, cameraAllowed(context))) {
            try { permission.launch(Manifest.permission.CAMERA) } catch (e: ActivityNotFoundException) { take(LabelScan.answered(false)) { } }
        }
    }
    problem?.let { why ->
        // Said by the status line when the button was pressed; this copy is the one stop once it has been read.
        Text(why, modifier = Modifier.oneStopWith(why))
        PageOpenButton(nav, PageRules.EQUIPMENT_PAGE_INSTEAD, "equipment")
    }
}

/** The scanner's screen. The first equipment label it reads opens that item as the website shows a scanned item. */
@Composable
fun LabelScanScreen(nav: NavHostController) {
    val context = LocalContext.current
    val view = LocalView.current
    val locked = LocalAppLocked.current
    val hasCamera = remember { context.packageManager.hasSystemFeature(PackageManager.FEATURE_CAMERA_ANY) }
    var allowed by remember { mutableStateOf(cameraAllowed(context)) }
    // The camera can be taken away in the phone's Settings while the app is behind: looked at again on the way back.
    val lifecycle = androidx.lifecycle.compose.LocalLifecycleOwner.current.lifecycle
    DisposableEffect(lifecycle) {
        val observer = androidx.lifecycle.LifecycleEventObserver { _, e ->
            if (e == androidx.lifecycle.Lifecycle.Event.ON_RESUME) allowed = cameraAllowed(context)
        }
        lifecycle.addObserver(observer)
        onDispose { lifecycle.removeObserver(observer) }
    }
    var failed by remember { mutableStateOf(false) }
    var refused by remember { mutableStateOf<String?>(null) }
    var opening by remember { mutableStateOf(false) }
    val reader = remember { LabelReader() }
    val problem = LabelScan.problem(hasCamera, allowed) ?: if (failed) LabelScan.CAMERA_FAILED else null
    fun leaveFor(route: String) = nav.navigate(route) { popUpTo(LabelScan.ROUTE) { inclusive = true } }
    Page {
        if (problem != null) {
            Announce(problem)
            Text(problem, modifier = Modifier.oneStopWith(problem))
            SecondaryButton(PageRules.EQUIPMENT_PAGE_INSTEAD) { leaveFor(pageRoute("equipment")) }
        } else {
        Text(PageRules.SCAN_HELP)
        refused?.let { Text(it, fontWeight = FontWeight.SemiBold, modifier = Modifier.padding(top = 8.dp).oneStopWith(it)) }
        // No camera under the app lock, and none once a label was read.
        if (!locked && !opening) LabelCamera(
            onCode = { code ->
                when (val read = reader.read(code)) {
                    is LabelRead.Item -> {
                        opening = true
                        // Said once, here; the item's page then opens with its own heading.
                        announce(view, PageRules.SCAN_READ)
                        leaveFor(pageRoute("equipment", mapOf("scan" to read.id.toString())))
                    }
                    LabelRead.NotALabel -> { refused = PageRules.SCAN_NOT_A_LABEL; announce(view, PageRules.SCAN_NOT_A_LABEL) }
                    LabelRead.Nothing -> { }
                }
            },
            onFailed = { failed = true },
        )
        }
    }
}

/**
 * The camera's picture, with each picture looked at for a QR code. The camera is held only while
 * this is on the screen: it is let go when the screen is left, when the app goes behind (the
 * camera follows the screen's lifecycle) and when the app locks (the caller takes this away).
 */
@Composable
private fun LabelCamera(onCode: (String) -> Unit, onFailed: () -> Unit) {
    val context = LocalContext.current
    val owner = androidx.lifecycle.compose.LocalLifecycleOwner.current
    val found by rememberUpdatedState(onCode)
    val failed by rememberUpdatedState(onFailed)
    val picture = remember {
        PreviewView(context).apply {
            // A plain view (not a surface above the window), so it is clipped and hidden as the rest of the screen is.
            implementationMode = PreviewView.ImplementationMode.COMPATIBLE
            scaleType = PreviewView.ScaleType.FILL_CENTER
            // Nothing of the view itself is a stop for a screen reader: the box around it carries the one label.
            importantForAccessibility = View.IMPORTANT_FOR_ACCESSIBILITY_NO_HIDE_DESCENDANTS
        }
    }
    DisposableEffect(owner) {
        val main = ContextCompat.getMainExecutor(context)
        val worker = Executors.newSingleThreadExecutor()
        var gone = false
        var provider: ProcessCameraProvider? = null
        var bound = emptyArray<UseCase>()
        val coming = ProcessCameraProvider.getInstance(context)
        coming.addListener({
            if (gone) return@addListener
            try {
                val cameras = coming.get()
                val which = when {
                    cameras.hasCamera(CameraSelector.DEFAULT_BACK_CAMERA) -> CameraSelector.DEFAULT_BACK_CAMERA
                    cameras.hasCamera(CameraSelector.DEFAULT_FRONT_CAMERA) -> CameraSelector.DEFAULT_FRONT_CAMERA
                    else -> null
                }
                if (which == null) { failed(); return@addListener }
                val shown = Preview.Builder().build().also { it.setSurfaceProvider(picture.surfaceProvider) }
                val looked = ImageAnalysis.Builder()
                    // Only the newest picture is looked at; the ones that came while one was being read are dropped.
                    .setBackpressureStrategy(ImageAnalysis.STRATEGY_KEEP_ONLY_LATEST)
                    .setResolutionSelector(ResolutionSelector.Builder().setResolutionStrategy(
                        ResolutionStrategy(Size(1280, 720), ResolutionStrategy.FALLBACK_RULE_CLOSEST_HIGHER_THEN_LOWER)).build())
                    .build()
                looked.setAnalyzer(worker) { image ->
                    // Only the text of a code leaves this block: the picture is closed here and never kept.
                    val text = try {
                        val grey = image.planes.firstOrNull()
                        if (grey == null) null
                        else LabelDecoder.decode(LabelDecoder.rows(grey.buffer, grey.rowStride, image.width, image.height), image.width, image.height)
                    } catch (e: RuntimeException) { null } finally { image.close() }
                    if (text != null) main.execute { if (!gone) found(text) }
                }
                cameras.bindToLifecycle(owner, which, shown, looked)
                provider = cameras
                bound = arrayOf(shown, looked)
            } catch (e: Exception) {
                failed()
            }
        }, main)
        onDispose {
            gone = true
            try { provider?.unbind(*bound) } catch (e: Exception) { }
            worker.shutdown()
        }
    }
    Box(Modifier.padding(top = 12.dp).fillMaxWidth().aspectRatio(1f).clip(RoundedCornerShape(12.dp))
        .semantics { contentDescription = PageRules.SCAN_CAMERA }) {
        AndroidView(factory = { picture }, modifier = Modifier.fillMaxSize())
    }
}
