package no.webeasy.app

import org.json.JSONObject
import java.io.File
import java.net.HttpURLConnection
import java.net.URI
import java.net.URLEncoder

class SharedApi(server: String) {
    private val base = URI(server.trim().trimEnd('/') + "/").also {
        require(it.scheme == "https" && it.host != null && it.userInfo == null && it.fragment == null && it.query == null) {
            "Enter the HTTPS address of the Webeasy server."
        }
    }
    private var token: String? = null
    private var revision: String? = null
    val address get() = base.toString()
    val contactPage get() = base.resolve("contact").toString()
    var role = ""
        private set

    fun signIn(username: String, password: String) {
        useSession(json("session", "POST", JSONObject().put("username", username).put("password", password)))
    }

    private fun useSession(session: JSONObject) {
        token = session.getString("token")
        role = session.getString("role")
    }

    fun signOut() { if (token != null) runCatching { json("session", "DELETE") }; token = null; revision = null }

    fun deleteAccount() {
        check(json("account", "DELETE").optBoolean("deleted")) { "Account deletion was not confirmed by the server." }
        token = null; revision = null
    }

    fun invite(username: String, role: String): String {
        val token = json("invitations", "POST", JSONObject().put("username", username).put("role", role)).getString("token")
        return "$base#invite=$token"
    }

    fun users(): JSONObject = json("users")

    fun updateUser(username: String, role: String?): JSONObject {
        val body = JSONObject().put("username", username)
        if (role != null) body.put("role", role)
        json("users", if (role == null) "DELETE" else "PUT", body)
        return users()
    }

    fun accept(token: String, password: String): String {
        val session = json("join", "POST", JSONObject().put("token", token).put("password", password))
        useSession(session)
        return session.getString("username")
    }

    companion object {
        fun invitation(value: String): Pair<SharedApi, String> {
            val input = value.trim()
            val token = input.substringAfter("#invite=", "")
            require(token.matches(Regex("[a-f0-9]{64}"))) { "Paste the complete Webeasy invitation." }
            return SharedApi(input.substringBefore("#invite=")) to token
        }
    }

    @Synchronized
    private fun request(path: String, method: String, type: String, body: ByteArray?, write: Boolean): ByteArray {
        val connection = base.resolve(path).toURL().openConnection() as HttpURLConnection
        try {
            connection.connectTimeout = 15_000
            connection.readTimeout = 90_000
            connection.instanceFollowRedirects = false
            connection.requestMethod = method
            token?.let { connection.setRequestProperty("Authorization", "Bearer $it") }
            if (write) connection.setRequestProperty("If-Match", revision ?: error("Load the shared site before editing it."))
            body?.let {
                connection.doOutput = true
                connection.setRequestProperty("Content-Type", type)
                connection.setFixedLengthStreamingMode(it.size)
                connection.outputStream.use { stream -> stream.write(it) }
            }
            val code = connection.responseCode
            check(code in 200..299) {
                val error = connection.errorStream?.use { stream ->
                    runCatching { JSONObject(stream.bufferedReader().readText()).getString("error") }.getOrNull()
                }
                error ?: "The Webeasy server returned HTTP $code."
            }
            connection.getHeaderField("ETag")?.let { revision = it }
            return connection.inputStream.use { it.readBytes() }
        } finally { connection.disconnect() }
    }

    fun json(path: String, method: String = "GET", body: JSONObject? = null, write: Boolean = false): JSONObject =
        JSONObject(request(path, method, "application/json", body?.toString()?.toByteArray(), write).toString(Charsets.UTF_8))

    fun media(filename: String): ByteArray = request("media/${encode(filename)}", "GET", "", null, false)

    fun upload(file: File, record: JSONObject): JSONObject {
        require(file.length() in 1..32L * 1024 * 1024) { "Media files must be 32 MB or smaller." }
        val query = listOf("id", "filename", "originalName").joinToString("&") { "$it=${encode(record.getString(it))}" }
        return JSONObject(request("media?$query", "POST", record.getString("mimeType"), file.readBytes(), true).toString(Charsets.UTF_8))
    }

    private fun encode(value: String) = URLEncoder.encode(value, "UTF-8").replace("+", "%20")
}
