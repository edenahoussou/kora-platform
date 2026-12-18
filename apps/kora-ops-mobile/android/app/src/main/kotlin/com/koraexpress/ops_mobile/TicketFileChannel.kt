package com.koraexpress.ops_mobile

import android.app.Activity
import android.content.ActivityNotFoundException
import android.content.ContentValues
import android.content.Intent
import android.content.pm.PackageManager
import android.os.Build
import android.os.Environment
import android.provider.MediaStore
import androidx.core.content.FileProvider
import io.flutter.plugin.common.BinaryMessenger
import io.flutter.plugin.common.MethodChannel
import java.io.File

/**
 * Billets PDF de « Mes ventes » : enregistrement dans les Téléchargements
 * du téléphone et envoi par WhatsApp.
 *
 * Méthode `saveToDownloads` (arguments `bytes`, `fileName`) : écrit le PDF
 * dans le dossier public « Download » via MediaStore (Android 10+, sans
 * permission) et répond `saved` ; avant Android 10, répond `unsupported`
 * (l'app propose alors le partage). `file_saver` n'écrivait que dans le
 * dossier privé de l'app, invisible pour l'agent.
 *
 * Méthode `sharePdf` (arguments `bytes`, `fileName`, `text`) : le PDF est
 * écrit dans `cacheDir/shared_tickets` (partagé par le FileProvider de
 * l'app, voir res/xml/apk_installer_paths.xml), puis remis à WhatsApp —
 * ou WhatsApp Business s'il est le seul installé — qui demande à qui
 * l'envoyer. Réponses : `sent` (WhatsApp ouvert) ou `not_installed`.
 */
class TicketFileChannel(
    private val activity: Activity,
    messenger: BinaryMessenger,
) {
    private val channel = MethodChannel(messenger, CHANNEL)

    init {
        channel.setMethodCallHandler { call, result ->
            when (call.method) {
                "sharePdf" -> {
                    val bytes = call.argument<ByteArray>("bytes")
                    val fileName = call.argument<String>("fileName") ?: "billet.pdf"
                    val text = call.argument<String>("text")
                    if (bytes == null || bytes.isEmpty()) {
                        result.error("empty_pdf", "PDF vide.", null)
                    } else {
                        try {
                            result.success(sharePdf(bytes, fileName, text))
                        } catch (error: Exception) {
                            result.error("share_failed", error.message, null)
                        }
                    }
                }
                "saveToDownloads" -> {
                    val bytes = call.argument<ByteArray>("bytes")
                    val fileName = call.argument<String>("fileName") ?: "billet.pdf"
                    if (bytes == null || bytes.isEmpty()) {
                        result.error("empty_pdf", "PDF vide.", null)
                    } else {
                        try {
                            result.success(saveToDownloads(bytes, fileName))
                        } catch (error: Exception) {
                            result.error("save_failed", error.message, null)
                        }
                    }
                }
                else -> result.notImplemented()
            }
        }
    }

    private fun sharePdf(bytes: ByteArray, fileName: String, text: String?): String {
        val target = WHATSAPP_PACKAGES.firstOrNull { isInstalled(it) } ?: return "not_installed"

        val directory = File(activity.cacheDir, SHARED_DIRECTORY).apply { mkdirs() }
        // Un seul fichier à la fois : les billets envoyés ne s'accumulent
        // pas dans le cache.
        directory.listFiles()?.forEach { it.delete() }
        val safeName = fileName.replace(Regex("[^A-Za-z0-9._-]"), "_")
        val file = File(directory, safeName).apply { writeBytes(bytes) }
        val uri = FileProvider.getUriForFile(activity, "${activity.packageName}.apk_installer", file)

        val intent = Intent(Intent.ACTION_SEND).apply {
            type = "application/pdf"
            setPackage(target)
            putExtra(Intent.EXTRA_STREAM, uri)
            if (!text.isNullOrBlank()) putExtra(Intent.EXTRA_TEXT, text)
            addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION)
        }

        return try {
            activity.startActivity(intent)
            "sent"
        } catch (_: ActivityNotFoundException) {
            "not_installed"
        }
    }

    private fun saveToDownloads(bytes: ByteArray, fileName: String): String {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.Q) return "unsupported"

        val resolver = activity.contentResolver
        val values = ContentValues().apply {
            put(MediaStore.Downloads.DISPLAY_NAME, fileName)
            put(MediaStore.Downloads.MIME_TYPE, "application/pdf")
            put(MediaStore.Downloads.RELATIVE_PATH, Environment.DIRECTORY_DOWNLOADS)
            put(MediaStore.Downloads.IS_PENDING, 1)
        }
        val uri = resolver.insert(MediaStore.Downloads.EXTERNAL_CONTENT_URI, values)
            ?: throw IllegalStateException("Téléchargements inaccessibles.")
        try {
            resolver.openOutputStream(uri)?.use { it.write(bytes) }
                ?: throw IllegalStateException("Écriture impossible.")
            values.clear()
            values.put(MediaStore.Downloads.IS_PENDING, 0)
            resolver.update(uri, values, null, null)
        } catch (error: Exception) {
            resolver.delete(uri, null, null)
            throw error
        }
        return "saved"
    }

    private fun isInstalled(packageName: String): Boolean = try {
        @Suppress("DEPRECATION")
        activity.packageManager.getPackageInfo(packageName, 0)
        true
    } catch (_: PackageManager.NameNotFoundException) {
        false
    }

    fun dispose() {
        channel.setMethodCallHandler(null)
    }

    companion object {
        const val CHANNEL = "kora.ops/ticket_files"
        const val SHARED_DIRECTORY = "shared_tickets"
        val WHATSAPP_PACKAGES = listOf("com.whatsapp", "com.whatsapp.w4b")
    }
}
