package no.webeasy.app

import android.content.Context
import android.security.keystore.KeyGenParameterSpec
import android.security.keystore.KeyProperties
import android.util.Base64
import org.json.JSONObject
import java.security.KeyStore
import javax.crypto.AEADBadTagException
import javax.crypto.Cipher
import javax.crypto.KeyGenerator
import javax.crypto.SecretKey
import javax.crypto.spec.GCMParameterSpec

class HostingCredentials(context: Context) {
    private val preferences = context.getSharedPreferences("hosting", Context.MODE_PRIVATE)
    private val alias = "webeasy.hosting"

    private fun existingKey(): SecretKey? =
        KeyStore.getInstance("AndroidKeyStore").apply { load(null) }.getKey(alias, null) as? SecretKey

    private fun createKey(): SecretKey =
        KeyGenerator.getInstance(KeyProperties.KEY_ALGORITHM_AES, "AndroidKeyStore").apply {
            init(KeyGenParameterSpec.Builder(alias, KeyProperties.PURPOSE_ENCRYPT or KeyProperties.PURPOSE_DECRYPT)
                .setBlockModes(KeyProperties.BLOCK_MODE_GCM).setEncryptionPaddings(KeyProperties.ENCRYPTION_PADDING_NONE).build())
        }.generateKey()

    fun save(connection: JSONObject) {
        val previous = load()
        if (previous != null && connection.optString("protocol") == previous.optString("protocol") &&
            connection.optString("host") == previous.optString("host") && connection.optInt("port") == previous.optInt("port") &&
            connection.optString("directory") == previous.optString("directory")) {
            for (field in listOf("publicPathPrefix", "uploadSubfolder")) {
                if (!connection.has(field) && previous.has(field)) connection.put(field, previous.getString(field))
            }
        }
        if (!connection.has("_hostKeyFingerprint") && previous != null &&
            connection.optString("protocol") == "sftp" && previous.optString("protocol") == "sftp" &&
            connection.optString("host") == previous.optString("host") && connection.optInt("port") == previous.optInt("port") &&
            previous.has("_hostKeyFingerprint")) {
            connection.put("_hostKeyFingerprint", previous.getString("_hostKeyFingerprint"))
        }
        val cipher = Cipher.getInstance("AES/GCM/NoPadding").apply {
            init(Cipher.ENCRYPT_MODE, existingKey() ?: createKey())
        }
        val encrypted = cipher.doFinal(connection.toString().toByteArray(Charsets.UTF_8))
        check(preferences.edit()
            .putString("iv", Base64.encodeToString(cipher.iv, Base64.NO_WRAP))
            .putString("data", Base64.encodeToString(encrypted, Base64.NO_WRAP)).commit())
    }
    fun load(): JSONObject? {
        val data = preferences.getString("data", null) ?: return null
        val iv = preferences.getString("iv", null) ?: return null
        val key = existingKey() ?: return null
        val cipher = Cipher.getInstance("AES/GCM/NoPadding").apply {
            init(Cipher.DECRYPT_MODE, key, GCMParameterSpec(128, Base64.decode(iv, Base64.NO_WRAP)))
        }
        // Restored preferences may still contain ciphertext from a previous installation.
        val plaintext = try { cipher.doFinal(Base64.decode(data, Base64.NO_WRAP)) }
            catch (_: AEADBadTagException) { return null }
        return JSONObject(String(plaintext, Charsets.UTF_8))
    }
    fun remove() {
        check(preferences.edit().clear().commit())
        KeyStore.getInstance("AndroidKeyStore").apply { load(null); if (containsAlias(alias)) deleteEntry(alias) }
    }
}
