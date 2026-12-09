package ru.caid.digitalhealth

import android.content.Context
import android.security.keystore.KeyGenParameterSpec
import android.security.keystore.KeyProperties
import android.util.Base64
import org.json.JSONObject
import java.net.URI
import java.security.KeyStore
import javax.crypto.Cipher
import javax.crypto.KeyGenerator
import javax.crypto.SecretKey
import javax.crypto.spec.GCMParameterSpec
import javax.net.ssl.HttpsURLConnection

data class Connection(val server: String, val token: String)

object Api {
    fun server(value: String): String {
        val target = URI(value.trim())
        require(target.scheme.equals("https", true) && target.host != null && target.userInfo == null &&
            target.rawQuery == null && target.rawFragment == null) { "Укажите HTTPS-адрес установки." }
        return target.toASCIIString().trimEnd('/') + "/"
    }

    fun request(server: String, action: String, body: JSONObject? = null, token: String? = null): JSONObject {
        val connection = (URI(Api.server(server) + "index.php?api=v1/" + action).toURL().openConnection() as HttpsURLConnection).apply {
            instanceFollowRedirects = false
            connectTimeout = 3500
            readTimeout = 5000
            setRequestProperty("Accept", "application/json")
            token?.let { setRequestProperty("Authorization", "Bearer $it") }
        }
        try {
            body?.let {
                connection.requestMethod = "POST"
                connection.doOutput = true
                connection.setRequestProperty("Content-Type", "application/json")
                connection.outputStream.use { output -> output.write(it.toString().toByteArray()) }
            }
            val status = connection.responseCode
            if (status == 401) throw SecurityException("Доступ отозван. Подключите устройство ещё раз.")
            val stream = if (status in 200..299) connection.inputStream else connection.errorStream
            val text = stream?.bufferedReader()?.use { it.readText() }.orEmpty()
            val reply = try { JSONObject(text) } catch (_: Exception) { throw IllegalStateException("Сервер не вернул сведения Digital Health.") }
            check(status in 200..299 && reply.optBoolean("success")) { reply.optString("message", "Сервер отклонил запрос.") }
            return reply.optJSONObject("data") ?: JSONObject()
        } finally {
            connection.disconnect()
        }
    }

    fun overview(connection: Connection) = request(connection.server, "overview", token = connection.token)
}

class Store(private val context: Context) {
    private val prefs = context.getSharedPreferences("digital-health", Context.MODE_PRIVATE)
    private val alias = "digital-health-pairing"

    private fun key(): SecretKey {
        val store = KeyStore.getInstance("AndroidKeyStore").apply { load(null) }
        val existing = store.getKey(alias, null) as? SecretKey
        if (existing != null) return existing
        val generator = KeyGenerator.getInstance(KeyProperties.KEY_ALGORITHM_AES, "AndroidKeyStore")
        generator.init(KeyGenParameterSpec.Builder(alias, KeyProperties.PURPOSE_ENCRYPT or KeyProperties.PURPOSE_DECRYPT)
            .setBlockModes(KeyProperties.BLOCK_MODE_GCM).setEncryptionPaddings(KeyProperties.ENCRYPTION_PADDING_NONE).build())
        return generator.generateKey()
    }

    fun save(value: Connection) {
        val cipher = Cipher.getInstance("AES/GCM/NoPadding")
        cipher.init(Cipher.ENCRYPT_MODE, key())
        prefs.edit().putString("server", value.server)
            .putString("token", Base64.encodeToString(cipher.doFinal(value.token.toByteArray()), Base64.NO_WRAP))
            .putString("iv", Base64.encodeToString(cipher.iv, Base64.NO_WRAP)).apply()
    }

    fun connection(): Connection? = try {
        val endpoint = prefs.getString("server", null)
        val encrypted = prefs.getString("token", null)
        val iv = prefs.getString("iv", null)
        if (endpoint == null || encrypted == null || iv == null) null else {
            val cipher = Cipher.getInstance("AES/GCM/NoPadding")
            cipher.init(Cipher.DECRYPT_MODE, key(), GCMParameterSpec(128, Base64.decode(iv, Base64.NO_WRAP)))
            Connection(endpoint, String(cipher.doFinal(Base64.decode(encrypted, Base64.NO_WRAP)), Charsets.UTF_8))
        }
    } catch (_: Exception) { null }

    fun widget(issues: Int, updated: Long) {
        prefs.edit().putInt("issues", issues).putLong("updated", updated).apply()
    }

    fun summary() = Pair(prefs.getInt("issues", 0), prefs.getLong("updated", 0))
    fun clear() { prefs.edit().clear().apply() }
}
