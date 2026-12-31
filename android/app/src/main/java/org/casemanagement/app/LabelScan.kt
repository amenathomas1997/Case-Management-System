package org.casemanagement.app

import com.google.zxing.BinaryBitmap
import com.google.zxing.DecodeHintType
import com.google.zxing.PlanarYUVLuminanceSource
import com.google.zxing.ReaderException
import com.google.zxing.common.HybridBinarizer
import com.google.zxing.qrcode.QRCodeReader
import java.nio.ByteBuffer

/*
 * 4.49.1: the equipment label scanner's rules, as the iPhone's (ios/Sources/WebsitePages.swift).
 *
 * "Scan an equipment label" on the Equipment screen reads the QR code of a label with the phone's
 * camera. Only the text of a code is read, on this phone (ZXing's core; no Google service), and of
 * that text only the item's number is taken (PageRules.scanId): the address in a code is never
 * opened. Nothing of what the camera sees is kept, logged or sent.
 */

/** What pressing "Scan an equipment label" does next. */
sealed class ScanStep {
    /** The scanner opens. */
    object Open : ScanStep()
    /** The phone asks whether the app may use the camera (the first time, or until it is refused for good). */
    object Ask : ScanStep()
    /** The scanner cannot open: [why] is said once, and shown under the button. */
    data class Refuse(val why: String) : ScanStep()
}

/** What one code the camera read means. */
sealed class LabelRead {
    /** An equipment label: the item with this number opens, and the scanner closes. */
    data class Item(val id: Int) : LabelRead()
    /** Some other code, seen for the first time: said once. */
    object NotALabel : LabelRead()
    /** Nothing to do or say: the same code as before is still in view, or a label was already read. */
    object Nothing : LabelRead()
}

object LabelScan {
    /** The scanner's screen. */
    const val ROUTE = "scanLabel"

    /** Why the scanner cannot be used now, or null when it can: a device with no camera, or the camera not allowed. */
    fun problem(hasCamera: Boolean, allowed: Boolean): String? =
        if (!hasCamera) PageRules.SCAN_NOT_SUPPORTED else if (!allowed) PageRules.SCAN_NO_CAMERA else null

    /** The button was pressed: the camera is asked for only here, and only when it is not allowed yet. */
    fun pressed(hasCamera: Boolean, allowed: Boolean): ScanStep =
        if (!hasCamera) ScanStep.Refuse(PageRules.SCAN_NOT_SUPPORTED) else if (allowed) ScanStep.Open else ScanStep.Ask

    /** The phone's question was answered (a refusal for good answers "no" without showing the question). */
    fun answered(granted: Boolean): ScanStep = if (granted) ScanStep.Open else ScanStep.Refuse(PageRules.SCAN_NO_CAMERA)

    /** The camera could not be started although it is allowed (another app holds it, or the phone has none that works). */
    const val CAMERA_FAILED = PageRules.SCAN_NOT_SUPPORTED
}

/**
 * The codes one open scanner has read. The camera sees the same code in many pictures a second:
 * a code that is not a label is said once, not once a picture, and after a label nothing more is read.
 */
class LabelReader {
    private var lastRefused: String? = null
    private var done = false

    fun read(code: String): LabelRead {
        if (done) return LabelRead.Nothing
        PageRules.scanId(code)?.let { done = true; return LabelRead.Item(it) }
        if (code == lastRefused) return LabelRead.Nothing
        lastRefused = code
        return LabelRead.NotALabel
    }
}

/** Reads the text of a QR code from one picture of the camera (its grey values). No other kind of code is looked for. */
object LabelDecoder {
    private val hints = mapOf(DecodeHintType.TRY_HARDER to true, DecodeHintType.CHARACTER_SET to "UTF-8")

    /**
     * The picture's grey values row after row with nothing between the rows: a camera's rows are
     * [rowStride] bytes apart, which can be more than the [width] of the picture.
     */
    fun rows(plane: ByteBuffer, rowStride: Int, width: Int, height: Int): ByteArray? {
        if (width <= 0 || height <= 0 || rowStride < width) return null
        val from = plane.duplicate()
        val out = ByteArray(width * height)
        for (y in 0 until height) {
            val start = y * rowStride
            if (start + width > from.limit()) return null
            from.position(start)
            from.get(out, y * width, width)
        }
        return out
    }

    /** The text of the QR code in the picture, or null when there is none that can be read. */
    fun decode(grey: ByteArray?, width: Int, height: Int): String? {
        if (grey == null || width <= 0 || height <= 0 || grey.size < width * height) return null
        return try {
            val source = PlanarYUVLuminanceSource(grey, width, height, 0, 0, width, height, false)
            QRCodeReader().decode(BinaryBitmap(HybridBinarizer(source)), hints).text?.takeIf { it.isNotEmpty() }
        } catch (e: ReaderException) {
            null
        } catch (e: RuntimeException) {
            // A damaged code can trip the reader on its numbers: it is a picture with no code, not a fault.
            null
        }
    }
}
