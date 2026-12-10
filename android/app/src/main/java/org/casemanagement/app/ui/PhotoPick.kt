package org.casemanagement.app.ui

import android.content.ActivityNotFoundException
import android.content.pm.PackageManager
import android.net.Uri
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.PickVisualMediaRequest
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.platform.LocalContext
import androidx.core.content.FileProvider
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.withContext
import org.casemanagement.app.Api
import java.io.File
import java.text.SimpleDateFormat
import java.util.Date
import java.util.Locale

/*
 * 4.45.0: a photo for a document upload or a message, as on the iPhone: taken with the phone's
 * camera app, or chosen from the photo library, beside "Choose a file".
 *
 * The camera is the phone's own camera app, opened only when the person chooses "Take a photo":
 * this app holds no camera permission and never asks for one, and never sees the camera itself.
 * The photo is written to the app's own temporary folder (not the gallery), sent, and then
 * removed: it is not kept on the phone. The photo library is the system photo picker, which hands
 * over the one photo chosen and needs no permission either.
 */

const val TAKE_PHOTO_LABEL = "Take a photo"
const val TAKE_PHOTO_SCAN_LABEL = "Take a photo (scan)"
const val PHOTO_LIBRARY_LABEL = "Choose from photo library"
const val CHOOSE_FILE_LABEL = "Choose a file (PDF, Word…)"
const val NO_CAMERA_APP = "No camera app on this phone could be opened. Choose from the photo library or choose a file instead."
const val NO_PHOTO_PICKER = "The photo library could not be opened. Choose a file instead."
const val PHOTO_NOT_SAVED = "The photo was not saved. Take it again, or choose one from the photo library."

/** The name a photo taken now is sent under, as the iPhone app's: "photo_20261208_143005.jpg". */
fun photoFileName(now: Date = Date()): String = "photo_" + SimpleDateFormat("yyyyMMdd_HHmmss", Locale.US).format(now) + ".jpg"

/** Where a photo being taken is written: under the documents folder, which goes at sign-out, another account and a wipe. */
fun cameraFolder(api: Api): File = File(api.docsFolder, "camera")

/** Removes every photo taken for sending (after it was sent, or the form was left): none is kept on the phone. */
fun deleteTakenPhotos(api: Api) { try { cameraFolder(api).deleteRecursively() } catch (e: Exception) { } }

/** Whether [uri] is a photo this app took (so the form says "photo" and removes it afterwards). */
fun isTakenPhoto(uri: Uri?): Boolean = uri?.path?.contains("/camera/photo_") == true

/** The file name of a photo this app took, from its address's path ("…/camera/photo_20261208_143005.jpg"); null for anything else. */
fun takenPhotoName(path: String?): String? =
    path?.takeIf { it.contains("/camera/photo_") }?.substringAfterLast('/')?.takeIf { Regex("^photo_\\d{8}_\\d{6}\\.jpg$").matches(it) }

/**
 * 4.45.0: a photo taken again replaces the one before it: only the photo that was replaced
 * ([oldPath]) is removed from [folder], never the new one ([newPath]), which is already there.
 * Nothing is removed when the old file was not a photo taken here, or is the same file.
 * True when a file was removed.
 */
fun removeReplacedPhoto(folder: File, oldPath: String?, newPath: String?): Boolean {
    val old = takenPhotoName(oldPath) ?: return false
    if (old == takenPhotoName(newPath)) return false
    return try { File(folder, old).delete() } catch (e: Exception) { false }
}

/** Removes the one photo taken at [uri] (it was replaced, or refused); other photos stay. */
fun deleteTakenPhoto(api: Api, uri: Uri?, replacedBy: Uri? = null) { removeReplacedPhoto(cameraFolder(api), uri?.path, replacedBy?.path) }

class PhotoSource(val hasCamera: Boolean, val take: () -> Unit, val library: () -> Unit)

/**
 * The two photo choices for a form. [onPicked] gets the photo's address and name, as the file
 * picker's result does (so the form sends it the same way); [onError] gets a refusal to show.
 */
@Composable
fun rememberPhotoSource(api: Api, onPicked: (Uri, String) -> Unit, onError: (String) -> Unit): PhotoSource {
    val context = LocalContext.current
    // Kept while the camera app is open (the app may be closed behind it and started again).
    var pending by rememberSaveable { mutableStateOf("") }
    val camera = rememberLauncherForActivityResult(ActivityResultContracts.TakePicture()) { saved ->
        val name = pending
        pending = ""
        if (name.isEmpty()) return@rememberLauncherForActivityResult
        val f = File(cameraFolder(api), name)
        if (saved && f.length() > 0) onPicked(FileProvider.getUriForFile(context, context.packageName + ".files", f), name)
        else { f.delete(); if (saved) onError(PHOTO_NOT_SAVED) }
    }
    val library = rememberLauncherForActivityResult(ActivityResultContracts.PickVisualMedia()) { uri ->
        if (uri != null) onPicked(uri, pickedName(context, uri))
    }
    // A photo left by an app that was closed before it was sent does not stay.
    LaunchedEffect(Unit) {
        if (pending.isEmpty()) withContext(Dispatchers.IO) {
            val old = System.currentTimeMillis() - 24L * 60 * 60 * 1000
            try { cameraFolder(api).listFiles { f -> f.lastModified() < old }?.forEach { it.delete() } } catch (e: Exception) { }
        }
    }
    val hasCamera = remember { context.packageManager.hasSystemFeature(PackageManager.FEATURE_CAMERA_ANY) }
    return PhotoSource(
        hasCamera = hasCamera,
        take = {
            try {
                val name = photoFileName()
                val f = File(cameraFolder(api), name)
                f.parentFile?.mkdirs()
                pending = name
                camera.launch(FileProvider.getUriForFile(context, context.packageName + ".files", f))
            } catch (e: ActivityNotFoundException) { pending = ""; onError(NO_CAMERA_APP) }
            catch (e: SecurityException) { pending = ""; onError(NO_CAMERA_APP) }
            catch (e: IllegalArgumentException) { pending = ""; onError(NO_CAMERA_APP) }
        },
        library = {
            try { library.launch(PickVisualMediaRequest(ActivityResultContracts.PickVisualMedia.ImageOnly)) }
            catch (e: ActivityNotFoundException) { onError(NO_PHOTO_PICKER) }
        },
    )
}

const val UPLOAD_NEEDS_FILE = "Still needed: a file. Take a photo, choose one from the photo library, or choose a file first."

/** Said once a file or photo is attached to the upload form. */
fun attachedWords(name: String): String = "$name attached. Ready to upload."
