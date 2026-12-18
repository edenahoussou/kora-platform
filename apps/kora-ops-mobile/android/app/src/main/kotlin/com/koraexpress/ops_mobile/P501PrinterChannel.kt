package com.koraexpress.ops_mobile

import android.app.Activity
import android.content.ComponentName
import android.content.Context
import android.content.Intent
import android.content.ServiceConnection
import android.graphics.Bitmap
import android.graphics.BitmapFactory
import android.graphics.Canvas
import android.graphics.Color
import android.graphics.Paint
import android.graphics.Typeface
import android.os.Binder
import android.os.Handler
import android.os.IBinder
import android.os.Looper
import android.os.Parcel
import android.util.Log
import io.flutter.plugin.common.BinaryMessenger
import io.flutter.plugin.common.MethodCall
import io.flutter.plugin.common.MethodChannel
import java.util.concurrent.CountDownLatch
import java.util.concurrent.Executors
import java.util.concurrent.TimeUnit
import java.util.concurrent.atomic.AtomicInteger

/**
 * Imprimante thermique 58 mm intégrée du terminal PDA « P501 » (fabricant
 * BLD, modèle N60) — canal `kora.ops/p501_printer`, côté Dart
 * `P501ThermalPrinter`.
 *
 * Le terminal n'a pas de SDK à embarquer : l'impression passe par le
 * service système `com.bld.server.print` (application préinstallée
 * « BLDPrintServer »), joint par l'action `android.bld.print.aidl.IPrint`.
 * Interface et codes de transaction relevés dans le dex de cette
 * application (16/12/2026) : on appelle le binder à la main plutôt que
 * d'embarquer un fichier AIDL recopié.
 *
 * Fonctionnement du pilote : une file d'impression. `open()`, puis des
 * éléments (`addImage`, `addLineFeed`), puis `start()` ; la fin arrive
 * par `IPrintListener.onPrintCallback(code)` — 0 : imprimé ; 3 : plus de
 * papier ; 2 : surchauffe ; autres : erreur.
 *
 * Le billet est dessiné ici en image (texte monospace + QR code fourni
 * par Dart) à la largeur du rouleau, 384 points, puis envoyé en bandes :
 * une seule image du billet entier dépasserait la taille maximale d'un
 * appel binder.
 *
 * Méthodes : `printImages` {pages: PNG[]} (billet PDF du serveur, rendu
 * par Dart), `printTicket` {lines, qrPng?} et `printBorderManifest`
 * {lines, logoPng?, copyNumber, totalCopies}. Réponse `true` une fois
 * l'impression confirmée ; sinon `PlatformException` de code
 * `NO_PRINTER`, `OUT_OF_PAPER`, `OVERHEAT` ou `PRINT_ERROR`.
 */
class P501PrinterChannel(
    private val activity: Activity,
    messenger: BinaryMessenger,
) {
    private val channel = MethodChannel(messenger, CHANNEL)
    private val worker = Executors.newSingleThreadExecutor()
    private val main = Handler(Looper.getMainLooper())

    @Volatile private var service: IBinder? = null
    private var connection: ServiceConnection? = null

    init {
        channel.setMethodCallHandler { call, result -> handle(call, result) }
    }

    fun dispose() {
        channel.setMethodCallHandler(null)
        connection?.let { runCatching { activity.applicationContext.unbindService(it) } }
        connection = null
        service = null
        worker.shutdown()
    }

    private fun handle(call: MethodCall, result: MethodChannel.Result) {
        if (call.method == "printImages") {
            val pages = call.argument<List<ByteArray>>("pages").orEmpty()
            perform(result) { printPage(document(pages.mapNotNull(::decode))) }
            return
        }
        val lines = call.argument<List<String>>("lines") ?: emptyList()
        val (top, bottom) = when (call.method) {
            "printTicket" -> null to call.argument<ByteArray>("qrPng")
            "printBorderManifest" -> call.argument<ByteArray>("logoPng") to null
            else -> {
                result.notImplemented()
                return
            }
        }
        perform(result) { printPage(render(lines, decode(top), decode(bottom))) }
    }

    private fun perform(result: MethodChannel.Result, job: () -> Unit) {
        worker.execute {
            val outcome = runCatching(job)
            main.post {
                outcome.fold(
                    onSuccess = { result.success(true) },
                    onFailure = { error ->
                        val failure = error as? PrinterFailure
                            ?: PrinterFailure("PRINT_ERROR", error.message ?: "Erreur de l'imprimante.")
                        Log.w(TAG, "impression refusée : ${failure.code} ${failure.message}")
                        result.error(failure.code, failure.message, null)
                    },
                )
            }
        }
    }

    private fun decode(png: ByteArray?): Bitmap? =
        png?.takeIf { it.isNotEmpty() }?.let { BitmapFactory.decodeByteArray(it, 0, it.size) }

    // ---- Impression -------------------------------------------------------

    /**
     * Les pages d'un PDF (le billet du serveur, 80 mm) l'une sous l'autre,
     * marges blanches retirées, à la largeur du rouleau : l'impression
     * reproduit le document à l'identique, réduit.
     */
    private fun document(pages: List<Bitmap>): Bitmap {
        if (pages.isEmpty()) throw PrinterFailure("PRINT_ERROR", "Le billet est vide.")
        val parts = pages.mapNotNull(::trimmed).map { page ->
            val height = maxOf(1, page.height * PAPER_WIDTH / page.width)
            Bitmap.createScaledBitmap(page, PAPER_WIDTH, height, true)
        }
        if (parts.isEmpty()) throw PrinterFailure("PRINT_ERROR", "Le billet est vide.")
        val sheet = Bitmap.createBitmap(
            PAPER_WIDTH,
            parts.sumOf { it.height } + MARGIN * (parts.size - 1),
            Bitmap.Config.ARGB_8888,
        )
        val canvas = Canvas(sheet)
        canvas.drawColor(Color.WHITE)
        var y = 0f
        for (part in parts) {
            canvas.drawBitmap(part, 0f, y, null)
            y += part.height + MARGIN
        }
        return sheet
    }

    /** [page] sans ses bords blancs ; `null` si la page est blanche. */
    private fun trimmed(page: Bitmap): Bitmap? {
        val width = page.width
        val pixels = IntArray(width)
        fun ink(color: Int): Boolean {
            if (Color.alpha(color) < 128) return false
            val luma = (Color.red(color) * 299 + Color.green(color) * 587 + Color.blue(color) * 114) / 1000
            return luma < 235
        }
        var top = -1
        var bottom = -1
        var left = width
        var right = -1
        for (y in 0 until page.height) {
            page.getPixels(pixels, 0, width, 0, y, width, 1)
            var first = -1
            var last = -1
            for (x in 0 until width) {
                if (ink(pixels[x])) {
                    if (first < 0) first = x
                    last = x
                }
            }
            if (first >= 0) {
                if (top < 0) top = y
                bottom = y
                left = minOf(left, first)
                right = maxOf(right, last)
            }
        }
        if (top < 0) return null
        val pad = 4
        left = maxOf(0, left - pad)
        right = minOf(width - 1, right + pad)
        top = maxOf(0, top - pad)
        bottom = minOf(page.height - 1, bottom + pad)
        return Bitmap.createBitmap(page, left, top, right - left + 1, bottom - top + 1)
    }

    private fun printPage(page: Bitmap) {
        val printer = connect()
        open(printer)

        val done = CountDownLatch(1)
        val code = AtomicInteger(-1)
        val listener = PrintListener { value ->
            code.set(value)
            done.countDown()
        }
        call(printer, TX_REGISTER_CALLBACK) { it.writeStrongBinder(listener) }
        try {
            var y = 0
            while (y < page.height) {
                val height = minOf(STRIP_HEIGHT, page.height - y)
                val strip = Bitmap.createBitmap(page, 0, y, page.width, height)
                call(printer, TX_ADD_IMAGE) {
                    it.writeInt(ALIGN_CENTER)
                    it.writeInt(1)
                    strip.writeToParcel(it, 0)
                }
                y += height
            }
            call(printer, TX_ADD_LINE_FEED) { it.writeInt(FEED_LINES) }
            call(printer, TX_START)

            if (!done.await(PRINT_TIMEOUT_SECONDS, TimeUnit.SECONDS)) {
                // Pas de rappel : on lit l'état de l'imprimante.
                code.set(callInt(printer, TX_GET_PRINTER_STATE) { it.writeInt(CHECK_ALL) })
            }
        } finally {
            runCatching { call(printer, TX_UNREGISTER_CALLBACK) { it.writeStrongBinder(listener) } }
            // Refermée après chaque billet : une imprimante laissée ouverte
            // (app réinstallée, arrêtée en cours) refuse le prochain `open()`.
            runCatching { callBool(printer, TX_CLOSE) }
        }

        when (code.get()) {
            STATUS_OK -> Unit
            STATUS_NO_PAPER -> throw PrinterFailure("OUT_OF_PAPER", "Plus de papier dans l'imprimante.")
            STATUS_HOT -> throw PrinterFailure("OVERHEAT", "L'imprimante est trop chaude : patientez un instant.")
            STATUS_NOT_OPEN -> throw PrinterFailure("NO_PRINTER", "L'imprimante du terminal n'est pas ouverte.")
            else -> throw PrinterFailure("PRINT_ERROR", "Impression interrompue (code ${code.get()}).")
        }
    }

    /**
     * Ouvre l'imprimante. Le pilote BLD refuse `open()` quand elle l'est
     * déjà (par une impression interrompue ou une version précédente de
     * l'app) : on la referme et on réessaie, sans vider la file.
     */
    private fun open(printer: IBinder) {
        if (callBool(printer, TX_OPEN)) return
        Log.i(TAG, "open() refusé (déjà ouverte : ${runCatching { callBool(printer, TX_IS_OPEN) }.getOrNull()})")
        runCatching { call(printer, TX_RESET_QUEUE) }
        runCatching { callBool(printer, TX_CLOSE) }
        Thread.sleep(REOPEN_DELAY_MS)
        if (callBool(printer, TX_OPEN)) return
        if (runCatching { callBool(printer, TX_IS_OPEN) }.getOrDefault(false)) return
        throw PrinterFailure("NO_PRINTER", "L'imprimante du terminal ne répond pas.")
    }

    /** Le billet en une image noir sur blanc de [PAPER_WIDTH] points. */
    private fun render(lines: List<String>, top: Bitmap?, qr: Bitmap?): Bitmap {
        val paint = Paint(Paint.ANTI_ALIAS_FLAG).apply {
            color = Color.BLACK
            typeface = Typeface.create(Typeface.MONOSPACE, Typeface.BOLD)
            textSize = 24f
        }
        // Taille telle que [LINE_WIDTH] caractères remplissent le rouleau.
        paint.textSize *= (PAPER_WIDTH - 8) / paint.measureText("M".repeat(LINE_WIDTH))
        val lineHeight = (paint.fontSpacing * 1.15f).toInt()

        // Le marqueur « [ QR CODE ] » et la ligne de données qui le suit
        // (le contenu du QR, tronqué) cèdent la place au vrai QR code.
        val rows = mutableListOf<Any>()
        var skipNext = false
        for (line in lines) {
            if (skipNext) {
                skipNext = false
                continue
            }
            if (qr != null && line.trim() == QR_MARKER) {
                rows += qr
                skipNext = true
            } else {
                rows += line
            }
        }
        if (qr != null && rows.none { it is Bitmap }) rows += qr

        fun scaled(image: Bitmap, maxWidth: Int): Bitmap {
            if (image.width <= maxWidth) return image
            val height = image.height * maxWidth / image.width
            return Bitmap.createScaledBitmap(image, maxWidth, height, false)
        }

        val images = mutableMapOf<Any, Bitmap>()
        top?.let { images[it] = scaled(it, PAPER_WIDTH * 2 / 3) }
        qr?.let { images[it] = scaled(it, QR_SIZE) }

        var height = MARGIN * 2
        top?.let { height += images.getValue(it).height + MARGIN }
        for (row in rows) {
            height += if (row is Bitmap) images.getValue(row).height + MARGIN else lineHeight
        }

        val page = Bitmap.createBitmap(PAPER_WIDTH, height, Bitmap.Config.ARGB_8888)
        val canvas = Canvas(page)
        canvas.drawColor(Color.WHITE)
        var y = MARGIN.toFloat()
        top?.let {
            val image = images.getValue(it)
            canvas.drawBitmap(image, ((PAPER_WIDTH - image.width) / 2).toFloat(), y, null)
            y += image.height + MARGIN
        }
        for (row in rows) {
            if (row is Bitmap) {
                val image = images.getValue(row)
                canvas.drawBitmap(image, ((PAPER_WIDTH - image.width) / 2).toFloat(), y, null)
                y += image.height + MARGIN
            } else {
                canvas.drawText(row as String, 4f, y - paint.ascent(), paint)
                y += lineHeight
            }
        }
        return page
    }

    // ---- Service BLD --------------------------------------------------------

    private fun connect(): IBinder {
        service?.takeIf { it.isBinderAlive }?.let { return it }

        val ready = CountDownLatch(1)
        val conn = object : ServiceConnection {
            override fun onServiceConnected(name: ComponentName?, binder: IBinder?) {
                service = binder
                ready.countDown()
            }

            override fun onServiceDisconnected(name: ComponentName?) {
                service = null
            }
        }
        val intent = Intent(SERVICE_ACTION).setPackage(SERVICE_PACKAGE)
        val bound = runCatching {
            activity.applicationContext.bindService(intent, conn, Context.BIND_AUTO_CREATE)
        }.getOrDefault(false)
        if (!bound) {
            throw PrinterFailure("NO_PRINTER", "Service d'impression du terminal introuvable.")
        }
        connection?.let { runCatching { activity.applicationContext.unbindService(it) } }
        connection = conn
        if (!ready.await(CONNECT_TIMEOUT_SECONDS, TimeUnit.SECONDS)) {
            throw PrinterFailure("NO_PRINTER", "Le service d'impression du terminal ne répond pas.")
        }
        return service ?: throw PrinterFailure("NO_PRINTER", "Service d'impression indisponible.")
    }

    private fun call(binder: IBinder, code: Int, write: (Parcel) -> Unit = {}): Parcel {
        val data = Parcel.obtain()
        val reply = Parcel.obtain()
        try {
            data.writeInterfaceToken(DESCRIPTOR)
            write(data)
            binder.transact(code, data, reply, 0)
            reply.readException()
            // Le Parcel de réponse est relu par l'appelant puis recyclé.
            val copy = Parcel.obtain()
            copy.appendFrom(reply, reply.dataPosition(), reply.dataAvail())
            copy.setDataPosition(0)
            return copy
        } finally {
            data.recycle()
            reply.recycle()
        }
    }

    private fun callBool(binder: IBinder, code: Int): Boolean =
        call(binder, code).let { reply -> (reply.readInt() != 0).also { reply.recycle() } }

    private fun callInt(binder: IBinder, code: Int, write: (Parcel) -> Unit): Int =
        call(binder, code, write).let { reply -> reply.readInt().also { reply.recycle() } }

    /** `IPrintListener` côté serveur BLD, écrit à la main comme [call]. */
    private class PrintListener(private val onResult: (Int) -> Unit) : Binder() {
        init {
            attachInterface(null, LISTENER_DESCRIPTOR)
        }

        override fun onTransact(code: Int, data: Parcel, reply: Parcel?, flags: Int): Boolean {
            if (code == INTERFACE_TRANSACTION) {
                reply?.writeString(LISTENER_DESCRIPTOR)
                return true
            }
            if (code == TX_ON_PRINT_CALLBACK) {
                data.enforceInterface(LISTENER_DESCRIPTOR)
                onResult(data.readInt())
                reply?.writeNoException()
                return true
            }
            return super.onTransact(code, data, reply, flags)
        }
    }

    private class PrinterFailure(val code: String, override val message: String) : Exception(message)

    companion object {
        const val CHANNEL = "kora.ops/p501_printer"
        private const val TAG = "KoraP501Printer"

        private const val SERVICE_ACTION = "android.bld.print.aidl.IPrint"
        private const val SERVICE_PACKAGE = "com.bld.server.print"
        private const val DESCRIPTOR = "android.bld.print.aidl.IPrint"
        private const val LISTENER_DESCRIPTOR = "android.bld.print.aidl.IPrintListener"

        // IPrint$Stub.TRANSACTION_* (BLDPrintServer).
        private const val TX_OPEN = 2
        private const val TX_CLOSE = 3
        private const val TX_IS_OPEN = 4
        private const val TX_RESET_QUEUE = 71
        private const val TX_GET_PRINTER_STATE = 7
        private const val TX_ADD_IMAGE = 52
        private const val TX_ADD_LINE_FEED = 54
        private const val TX_START = 55
        private const val TX_REGISTER_CALLBACK = 56
        private const val TX_UNREGISTER_CALLBACK = 57
        private const val TX_ON_PRINT_CALLBACK = 1

        // PrintConfig (BLDPrintServer).
        private const val ALIGN_CENTER = 2
        private const val CHECK_ALL = 1
        private const val STATUS_OK = 0
        private const val STATUS_HOT = 2
        private const val STATUS_NO_PAPER = 3
        private const val STATUS_NOT_OPEN = 16
        private const val PAPER_WIDTH = 384

        private const val LINE_WIDTH = 32
        private const val QR_MARKER = "[ QR CODE ]"
        private const val QR_SIZE = 280
        private const val MARGIN = 12
        private const val STRIP_HEIGHT = 200
        private const val FEED_LINES = 4
        private const val CONNECT_TIMEOUT_SECONDS = 5L
        private const val REOPEN_DELAY_MS = 300L
        private const val PRINT_TIMEOUT_SECONDS = 30L
    }
}
