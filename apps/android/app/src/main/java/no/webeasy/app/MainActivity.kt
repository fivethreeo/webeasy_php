package no.webeasy.app

import android.annotation.SuppressLint
import android.content.Intent
import android.graphics.BitmapFactory
import android.net.Uri
import android.os.Bundle
import android.provider.OpenableColumns
import android.webkit.JavascriptInterface
import android.webkit.WebChromeClient
import android.webkit.WebResourceRequest
import android.webkit.WebResourceResponse
import android.webkit.WebView
import android.webkit.WebViewClient
import androidx.activity.ComponentActivity
import androidx.activity.compose.BackHandler
import androidx.activity.compose.setContent
import androidx.activity.result.PickVisualMediaRequest
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.foundation.Image
import androidx.compose.foundation.clickable
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.foundation.layout.*
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.material3.*
import androidx.compose.ui.Alignment
import androidx.compose.runtime.*
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.asImageBitmap
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.layout.ContentScale
import androidx.compose.ui.platform.LocalConfiguration
import androidx.compose.ui.platform.LocalUriHandler
import androidx.compose.ui.text.input.KeyboardCapitalization
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.text.input.PasswordVisualTransformation
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.text.selection.SelectionContainer
import androidx.compose.ui.text.font.FontFamily
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.compose.ui.viewinterop.AndroidView
import androidx.core.content.FileProvider
import androidx.webkit.WebViewAssetLoader
import com.google.mlkit.vision.barcode.BarcodeScanning
import com.google.mlkit.vision.barcode.BarcodeScannerOptions
import com.google.mlkit.vision.barcode.common.Barcode
import com.google.mlkit.vision.common.InputImage
import org.json.JSONArray
import org.json.JSONObject
import org.json.JSONTokener
import java.io.ByteArrayInputStream
import java.io.File
import java.net.URLConnection
import java.time.Instant
import java.time.LocalDate
import java.time.ZoneOffset
import java.util.UUID
import java.util.concurrent.Executors
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.suspendCancellableCoroutine
import kotlinx.coroutines.withContext

class MainActivity : ComponentActivity() {
    private val worker = Executors.newSingleThreadExecutor()
    @Volatile private var sessionStore: ContentStore? = null
    private val store get() = checkNotNull(sessionStore) { "Sign in to Webeasy." }
    private var role by mutableStateOf("")
    private lateinit var generator: WebView
    private var project by mutableStateOf<JSONObject?>(null)
    private var catalog by mutableStateOf<JSONObject?>(null)
    private var revision by mutableIntStateOf(0)
    private var savedMark by mutableIntStateOf(0)
    private var status by mutableStateOf("")
    private var ready by mutableStateOf(false)
    private var advancedUI by mutableStateOf(false)
    private var busy by mutableStateOf(false)
    private var tab by mutableIntStateOf(0)
    private val listTitles = mutableStateListOf("", "")
    private val listDates = mutableStateListOf("", "")
    private val screens = mutableStateListOf<Screen>()
    private var pendingMedia: PendingMedia? = null
    private var pendingMediaDetails by mutableStateOf<PendingMediaDetails?>(null)
    private var pendingLinkDetails by mutableStateOf<PendingLinkDetails?>(null)
    private var pendingQRPhoto: File? = null
    private var invitationQRScan = false
    private var invitationLink by mutableStateOf("")
    private var joining by mutableStateOf(false)
    private var joinedAccount by mutableStateOf<Pair<String, String>?>(null)
    private val drafts = ContentDrafts()
    private var pendingBack by mutableStateOf<Screen?>(null)
    private var pendingHostKey by mutableStateOf<HostKeyApproval?>(null)
    private var hostKeyForTemplates = false
    private var pendingHostingAction by mutableStateOf<(() -> Unit)?>(null)
    private val hosting by lazy { HostingCredentials(this) }
    private var hostingStatus by mutableStateOf("")
    private var hostingServer by mutableStateOf<String?>(null)
    private var hostingDirectory by mutableStateOf("")
    private var publicPathPrefix by mutableStateOf("")
    private var uploadSubfolder by mutableStateOf("")
    private var manualHosting by mutableStateOf(false)
    private var manualProtocol by mutableStateOf("sftp")
    private var manualHost by mutableStateOf("")
    private var manualPort by mutableStateOf("22")
    private var manualUsername by mutableStateOf("")
    private var manualPassword by mutableStateOf("")
    private var manualDirectory by mutableStateOf("")
    private var savedPublicPathPrefix by mutableStateOf("")
    private var savedUploadSubfolder by mutableStateOf("")
    private var savedContent by mutableStateOf<String?>(null)
    private var publishedContent by mutableStateOf<String?>(null)
    private val automaticSlugs = mutableSetOf<String>()
    private val directoryTools by lazy { DirectoryTools(this) }
    private var backupDirectory by mutableStateOf("")
    private var backups by mutableStateOf<List<DirectoryTools.Backup>>(emptyList())
    private var pendingRestore by mutableStateOf<DirectoryTools.Backup?>(null)

    private fun loadPublishingSettings(connection: JSONObject) {
        backups = emptyList(); pendingRestore = null; pendingHostingAction = null; pendingHostKey = null
        hostingServer = if (connection.has("host"))
            "${connection.getString("protocol").uppercase(java.util.Locale.ROOT)} ${connection.getString("host")}:${connection.getInt("port")}" else null
        hostingDirectory = connection.optString("directory")
        publicPathPrefix = connection.optString("publicPathPrefix")
        uploadSubfolder = connection.optString("uploadSubfolder")
        savedPublicPathPrefix = publicPathPrefix
        savedUploadSubfolder = uploadSubfolder
    }
    private fun publishingSettingsChanged() = publicPathPrefix != savedPublicPathPrefix || uploadSubfolder != savedUploadSubfolder

    private fun savePublishingSettings() {
        if (!ready || busy) return
        busy = true
        val input = JSONObject().put("publicPathPrefix", publicPathPrefix).put("uploadSubfolder", uploadSubfolder)
        generator.evaluateJavascript("window.WebeasyGenerator.readPublishingSettings(${JSONObject.quote(input.toString())})") { serialized ->
            val output = runCatching { JSONObject(JSONTokener(serialized).nextValue() as String) }.getOrNull()
            val settings = output?.optJSONObject("settings")
            if (settings == null) {
                hostingStatus = output?.optString("error") ?: "Cannot validate publishing settings."
                busy = false
                return@evaluateJavascript
            }
            worker.execute {
                runCatching {
                    val connection = hosting.load() ?: error("Import your hosting setup QR first.")
                    connection.put("publicPathPrefix", settings.getString("publicPathPrefix"))
                    connection.put("uploadSubfolder", settings.getString("uploadSubfolder"))
                    hosting.save(connection)
                    connection
                }.fold(onSuccess = { connection -> runOnUiThread {
                    loadPublishingSettings(connection); hostingStatus = "Publishing settings saved."; busy = false
                } }, onFailure = { runOnUiThread {
                    hostingStatus = it.message ?: "Cannot save publishing settings."; busy = false
                } })
            }
        }
    }

    private data class Screen(val kind: String, val record: JSONObject? = null, val url: String? = null, val directory: File? = null,
                              val contentKey: String? = null)
    private data class PendingMedia(val id: String, val kind: String, val view: WebView?, val basename: String,
                                    val width: Int?, val quality: Int?, val coverRecord: JSONObject? = null, val coverAlt: String = "")
    private data class PendingMediaDetails(val id: String, val kind: String, val view: WebView?, val coverRecord: JSONObject? = null)
    private data class PendingLinkDetails(val id: String, val view: WebView, val details: JSONObject)

    private val mediaPicker = registerForActivityResult(ActivityResultContracts.PickVisualMedia()) { uri ->
        val pending = pendingMedia ?: return@registerForActivityResult
        pendingMedia = null
        if (uri == null) { pending.view?.let { respond(it, pending.id) }; return@registerForActivityResult }
        if (pending.coverRecord != null) busy = true
        worker.execute {
            runCatching {
                val name = contentResolver.query(uri, arrayOf(OpenableColumns.DISPLAY_NAME), null, null, null)?.use {
                    if (it.moveToFirst()) it.getString(0) else "media"
                } ?: "media"
                val type = contentResolver.getType(uri) ?: URLConnection.guessContentTypeFromName(name) ?: ""
                require(type.startsWith("${pending.kind}/"))
                store.importMedia(contentResolver.openInputStream(uri) ?: error("Cannot read media."), type, name,
                    pending.basename, pending.width, pending.quality, if (pending.coverRecord != null) 1200 else null)
            }.fold(onSuccess = { media ->
                runOnUiThread {
                    project?.getJSONArray("media")?.put(media)
                    pending.view?.let { respond(it, pending.id, media) }
                    pending.coverRecord?.let {
                        it.put("coverMediaId", media.getString("id")).put("coverAlt", pending.coverAlt)
                        changed(); busy = false
                    }
                }

            }, onFailure = { error ->
                pending.view?.let { respond(it, pending.id, error = error.message ?: "Cannot import media.") }
                if (pending.coverRecord != null) runOnUiThread { busy = false; status = error.message ?: "Cannot import cover." }
            })
        }
    }

    private val qrPicker = registerForActivityResult(ActivityResultContracts.PickVisualMedia()) { uri ->
        if (uri != null) {
            runCatching { InputImage.fromFilePath(this, uri) }
                .onSuccess { readQR(it, invitationQRScan) }.onFailure { qrStatus(invitationQRScan, "Cannot read this picture.") }
        }
    }
    private val qrCamera = registerForActivityResult(ActivityResultContracts.TakePicture()) { success ->
        val photo = pendingQRPhoto
        pendingQRPhoto = null
        if (photo != null) {
            try {
                if (success) readQR(InputImage.fromFilePath(this,
                    FileProvider.getUriForFile(this, "$packageName.exports", photo)), invitationQRScan)
            } catch (_: Exception) {
                qrStatus(invitationQRScan, "Cannot read this QR picture.")
            } finally {
                photo.delete()
            }
        }
    }

    private fun photographQR() {
        runCatching {
            pendingQRPhoto?.delete()
            val directory = File(cacheDir, "exports").apply { mkdirs() }
            val photo = File.createTempFile("hosting-qr-", ".jpg", directory)
            pendingQRPhoto = photo
            qrCamera.launch(FileProvider.getUriForFile(this, "$packageName.exports", photo))
        }.onFailure {
            pendingQRPhoto?.delete()
            pendingQRPhoto = null
            qrStatus(invitationQRScan, "Camera is unavailable.")
        }
    }

    private fun qrStatus(invite: Boolean, message: String) {
        if (invite) status = message else hostingStatus = message
    }

    private fun readQR(image: InputImage, invite: Boolean) {
        qrStatus(invite, "Reading QR on this phone...")
        val scanner = BarcodeScanning.getClient(BarcodeScannerOptions.Builder().setBarcodeFormats(Barcode.FORMAT_QR_CODE).build())
        scanner.process(image).addOnSuccessListener(this) { codes ->
            val code = codes.singleOrNull()?.rawValue
            if (invite) {
                if (code != null && runCatching { SharedApi.invitation(code) }.isSuccess) {
                    joining = true
                    invitationLink = code
                    status = ""
                } else status = "Choose a picture containing one Webeasy invitation QR."
            } else if (code == null) hostingStatus = "Choose a picture containing one Webeasy hosting setup QR."
            else importHostingQR(code)
        }.addOnFailureListener(this) { qrStatus(invite, "Cannot read this QR picture.") }
            .addOnCompleteListener { scanner.close() }
    }
    private fun saveManualHosting() {
        val connection = JSONObject().put("protocol", manualProtocol).put("host", manualHost).put("port", manualPort.trim().toIntOrNull() ?: 0)
            .put("username", manualUsername).put("password", manualPassword).put("directory", manualDirectory)
        importHostingQR(JSONObject().put("version", 1).put("kind", "webeasy-publish").put("connection", connection).toString()) {
            manualPassword = ""; manualHosting = false
        }
    }
    private fun importHostingQR(code: String, onSaved: () -> Unit = {}) {
        if (!ready) { hostingStatus = "Wait for the app to finish opening, then try again."; return }
        generator.evaluateJavascript("window.WebeasyGenerator.readConnection(${JSONObject.quote(code)})") { serialized ->
            val output = runCatching { JSONObject(JSONTokener(serialized).nextValue() as String) }.getOrNull()
            val connection = output?.optJSONObject("connection")
            if (connection == null) { hostingStatus = output?.optString("error") ?: "Cannot read this hosting QR."; return@evaluateJavascript }
            worker.execute {
                runCatching { hosting.save(connection) }.fold(
                    onSuccess = { runOnUiThread {
                        loadPublishingSettings(connection)
                        hostingStatus = "Hosting added successfully."
                        onSaved()
                    } },
                    onFailure = { runOnUiThread { hostingStatus = "Cannot save hosting securely." } })
            }
        }
    }

    @OptIn(ExperimentalMaterial3Api::class, ExperimentalLayoutApi::class)
    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        advancedUI = getSharedPreferences("editor-ui", MODE_PRIVATE).getBoolean("advanced", false)
        backupDirectory = getSharedPreferences("editor-ui", MODE_PRIVATE).getString("hosting-backup-directory", "") ?: ""
        tab = savedInstanceState?.getInt("selectedTab", 0)?.takeIf { it in 0..4 } ?: 0
        savedInstanceState?.getString("hostingQRPhoto")?.takeIf {
            it.startsWith("hosting-qr-") && it.endsWith(".jpg") && File(it).name == it
        }?.let { pendingQRPhoto = File(File(cacheDir, "exports"), it) }
        invitationQRScan = savedInstanceState?.getBoolean("invitationQRScan") == true
        generator = localWebView().apply {
            webViewClient = client(loader(), onFinished = { ready = true })
            loadUrl("$base/assets/website/generator.html")
        }
        worker.execute {
            runCatching { hosting.load() }.getOrNull()?.let { connection ->
                runOnUiThread {
                    loadPublishingSettings(connection)
                }
            }
        }
        setContent {
            MaterialTheme {
                if (project == null) {
                    SignIn()
                    return@MaterialTheme
                }
                BackHandler(enabled = screens.isNotEmpty()) { back() }
                pendingHostKey?.let { key ->
                    AlertDialog(onDismissRequest = { pendingHostKey = null; pendingHostingAction = null }, title = { Text(ui("Trust SFTP server key?")) },
                        text = { Text("${key.host}:${key.port}\n${key.fingerprint}\n" + ui("Compare this fingerprint with your server before trusting it. No password has been sent.")) },
                        confirmButton = { Button(onClick = {
                            runCatching {
                                val connection = hosting.load() ?: error("Import hosting first.")
                                check(connection.getString("host") == key.host && connection.getInt("port") == key.port)
                                hosting.save(connection.put("_hostKeyFingerprint", key.fingerprint))
                                pendingHostKey = null
                                val action = pendingHostingAction
                                pendingHostingAction = null
                                if (action != null) action() else if (hostKeyForTemplates) loadServerTemplates()
                            }.onFailure { status = "Cannot save the trusted server key." }
                        }) { Text(ui(if (hostKeyForTemplates && pendingHostingAction == null) "Trust and load" else "Trust and continue")) } },
                        dismissButton = { OutlinedButton(onClick = { pendingHostKey = null; pendingHostingAction = null }) { Text(ui("Cancel")) } })
                }
                pendingBack?.let { target ->
                    AlertDialog(onDismissRequest = { pendingBack = null }, title = { Text(ui("Save changes?")) },
                        text = { Text(ui("Save changes before going back? Don't save discards changes to this item.")) },
                        confirmButton = { Button(onClick = {
                            pendingBack = null
                            generate(false, afterSave = { if (screens.lastOrNull() === target) popScreen() })
                        }, enabled = ready && !busy && role != "viewer") { Text(ui("Save and publish")) } },
                        dismissButton = { FlowRow(horizontalArrangement = Arrangement.spacedBy(8.dp), verticalArrangement = Arrangement.spacedBy(8.dp)) {
                            OutlinedButton(onClick = {
                                drafts.discard(target.record!!, project!!); changed(); status = "Changes discarded."
                                pendingBack = null; popScreen()
                            }) { Text(ui("Don't save")) }
                            OutlinedButton(onClick = { pendingBack = null }) { Text(ui("Cancel")) }
                        } })
                }
                pendingRestore?.let { backup ->
                    AlertDialog(onDismissRequest = { pendingRestore = null }, title = { Text(ui("Restore this backup?")) },
                        text = { Text(ui("This replaces the database, media, customizations and current unsaved edits. Hosting credentials are not changed.")) },
                        confirmButton = { Button(onClick = { pendingRestore = null; restoreBackup(backup) }, enabled = !busy) { Text(ui("Restore")) } },
                        dismissButton = { OutlinedButton(onClick = { pendingRestore = null }) { Text(ui("Cancel")) } })
                }
                val primaryNavigation = screens.isEmpty()
                val tablet = LocalConfiguration.current.smallestScreenWidthDp >= 600
                Box(Modifier.fillMaxSize()) {
                    Scaffold(bottomBar = {
                        if (primaryNavigation && !tablet) PrimaryNavigation(rail = false, selectedTab = tab, admin = role == "admin", onSelect = { tab = it })
                    }, topBar = {
                        TopAppBar(title = { Text(screens.lastOrNull()?.record?.optString("title")?.takeIf(String::isNotEmpty)
                            ?: if (screens.lastOrNull()?.kind == "templates") ui("Templates") else "Webeasy",
                            maxLines = 1, overflow = TextOverflow.Ellipsis) },
                            navigationIcon = { if (screens.isNotEmpty()) OutlinedButton(onClick = ::back,
                                contentPadding = PaddingValues(horizontal = 12.dp)) { Text(getString(R.string.back)) } },
                            actions = {
                                var addMenu by remember { mutableStateOf(false) }
                                Box {
                                    OutlinedButton(onClick = { addMenu = true }, enabled = ready && !busy && project != null,
                                        contentPadding = PaddingValues(horizontal = 12.dp)) { Text("+ " + ui("Add")) }
                                    DropdownMenu(expanded = addMenu, onDismissRequest = { addMenu = false }) {
                                        DropdownMenuItem(text = { Text(ui("Add page")) }, onClick = { addMenu = false; addRecord("page") })
                                        DropdownMenuItem(text = { Text(ui("Add news")) }, onClick = { addMenu = false; addRecord("news") })
                                    }
                                }
                                Spacer(Modifier.width(8.dp))
                                val unsaved = revision != savedMark || screens.lastOrNull()?.let {
                                    it.kind in listOf("page", "news") && it.record != null && drafts.hasChanges(it.record, project!!)
                                } == true
                                val saveEnabled = ready && !busy && project != null && role != "viewer"
                                if (unsaved) Button(onClick = { generate(false) }, enabled = saveEnabled,
                                    colors = ButtonDefaults.buttonColors(containerColor = MaterialTheme.colorScheme.error,
                                        contentColor = MaterialTheme.colorScheme.onError),
                                    contentPadding = PaddingValues(horizontal = 12.dp)) { Text(ui("Save and publish") + " •") }
                                else OutlinedButton(onClick = { generate(false) }, enabled = saveEnabled,
                                    contentPadding = PaddingValues(horizontal = 12.dp)) { Text(ui("Save and publish")) }
                                Spacer(Modifier.width(8.dp))
                                OutlinedButton(onClick = { generate(true, export = true) }, enabled = ready && !busy && project != null,
                                    contentPadding = PaddingValues(horizontal = 12.dp)) { Text(ui("Export")) }
                            })
                    }) { padding ->
                        Row(Modifier.fillMaxSize().padding(padding).consumeWindowInsets(padding)) {
                            if (primaryNavigation && tablet) PrimaryNavigation(rail = true, selectedTab = tab, admin = role == "admin", onSelect = { tab = it })
                            Column(Modifier.weight(1f).fillMaxHeight()) {
                                val screen = screens.lastOrNull()
                                if (screen?.contentKey == null) Text(ui(status), Modifier.padding(16.dp))
                                when {
                                    screen?.url != null -> key(screen.url, screen.directory) { Preview(screen) }
                                    screen?.contentKey != null -> key(screen.record!!.getString("id"), screen.contentKey) {
                                        RichField(screen.record, screen.contentKey)
                                    }
                                    screen?.kind == "template" -> TemplateSource(screen.record!!)
                                    screen?.kind == "templates" -> Templates()
                                    screen?.kind == "customization" -> Customizations()
                                    screen?.kind == "backups" -> Backups()
                                    screen?.kind == "hosting" -> HostingTools()
                                    screen?.record != null -> key(screen.record.getString("id")) { RecordForm(screen, revision) }
                                    else -> RootList(revision)
                                }
                            }
                        }
                    }
                    pendingMediaDetails?.let { pending -> key(pending.id) { MediaDetails(pending) } }
                    pendingLinkDetails?.let { pending -> key(pending.id) {
                        LinkDetails(pending.details, validate = { href, completion ->
                            pending.view.evaluateJavascript("window.WebeasyField.validLink(${JSONObject.quote(href)})") { result ->
                                completion(result == "true")
                            }
                        }, finish = { result ->
                            if (pendingLinkDetails?.id == pending.id) {
                                pendingLinkDetails = null
                                respond(pending.view, pending.id, result ?: JSONObject.NULL)
                            }
                        })
                    } }
                }
            }
        }
    }

    override fun onSaveInstanceState(outState: Bundle) {
        pendingQRPhoto?.let { outState.putString("hostingQRPhoto", it.name) }
        outState.putBoolean("invitationQRScan", invitationQRScan)
        outState.putInt("selectedTab", tab)
        super.onSaveInstanceState(outState)
    }

    private fun newsPath(): String {
        val map = mapOf('æ' to "ae", 'Æ' to "ae", 'ø' to "o", 'Ø' to "o", 'å' to "a", 'Å' to "a")
        val slug = (project?.optString("newsLabel") ?: "").map { c -> map[c] ?: if (c in 'a'..'z' || c in '0'..'9') "$c" else if (c in 'A'..'Z') "${c + 32}" else "-" }
            .joinToString("").replace(Regex("-+"), "-").trim('-')
        return slug.ifEmpty { "news" }
    }

    private fun changed() {
        project?.let { content ->
            val home = content.optString("homePageId")
            if (pagePath(home) == null) content.put("homePageId", content.getJSONArray("pages").optJSONObject(0)?.getString("id") ?: JSONObject.NULL)
        }
        revision += 1; status = "Unsaved changes."
    }
    private fun addRecord(kind: String) {
        val collection = project?.getJSONArray(if (kind == "page") "pages" else "news") ?: return
        val record = create(kind, collection); collection.put(record); changed(); screens.add(Screen(kind, record))
    }
    private fun back() {
        if (busy || screens.isEmpty()) return
        val screen = screens.last()
        if (screen.kind in listOf("page", "news") && drafts.hasChanges(screen.record!!, project!!)) pendingBack = screen
        else popScreen()
    }
    private fun popScreen() { screens.removeAt(screens.lastIndex).directory?.deleteRecursively() }
    private fun JSONArray.records() = List(length()) { getJSONObject(it) }
    private fun array(record: JSONObject, key: String): JSONArray = record.optJSONArray(key) ?: JSONArray().also { record.put(key, it) }

    private fun create(kind: String, siblings: JSONArray): JSONObject {
        val prefix = if (kind == "news") "news" else "page"
        val record = JSONObject().put("id", UUID.randomUUID().toString()).put("title", "New $prefix").put("menuTitle", "New page")
            .put("date", LocalDate.now().toString()).put("heading", if (kind == "section") "New section" else "")
            .put("content", "<p></p>").put("shortContent", "<p></p>").put("sections", JSONArray()).put("asides", JSONArray()).put("children", JSONArray())
        record.put("slug", ContentSlugs.generated("New $prefix", kind, record, siblings.records(),
            kind == "page" && siblings === project?.optJSONArray("pages")))
        if (kind in listOf("page", "news")) automaticSlugs.add(record.getString("id"))
        return record
    }

    private fun currentCatalog(remote: ContentStore = store): JSONObject {
        val result = JSONObject(assets.open("website/catalog.json").bufferedReader().use { it.readText() })
        remote.templateSources()?.let { sources ->
            for (group in listOf("templates", "components")) {
                for (entry in result.getJSONArray(group).records()) {
                    val path = "webeasy_templates/$group/${entry.getString("id")}.html"
                    if (sources.has(path)) entry.put("source", sources.getString(path))
                }
            }
        }
        return result
    }

    private fun slugSiblings(record: JSONObject, kind: String): Pair<List<JSONObject>, Boolean> {
        val root = project?.optJSONArray(if (kind == "news") "news" else "pages") ?: return emptyList<JSONObject>() to false
        if (kind == "news") return root.records() to false
        fun find(pages: JSONArray): JSONArray? {
            if (pages.records().any { it.getString("id") == record.getString("id") }) return pages
            for (page in pages.records()) page.optJSONArray("children")?.let { find(it) }?.let { return it }
            return null
        }
        val siblings = find(root) ?: return emptyList<JSONObject>() to false
        return siblings.records() to (siblings === root)
    }

    private fun resolveSlugConflicts() {
        val content = project ?: return
        var resolved = false
        fun pages(items: JSONArray, root: Boolean) {
            resolved = ContentSlugs.resolve(items.records(), drafts::isSaved, rootPage = root) || resolved
            items.records().forEach { it.optJSONArray("children")?.let { children -> pages(children, false) } }
        }
        pages(content.getJSONArray("pages"), true)
        resolved = ContentSlugs.resolve(content.getJSONArray("news").records(), drafts::isSaved, news = true) || resolved
        if (resolved) changed()
    }

    @OptIn(ExperimentalMaterial3Api::class)
    @Composable
    private fun RootList(revision: Int) {
        if (tab == 2) {
            Settings()
            return
        }
        if (tab == 4) {
            if (role == "admin") Users()
            return
        }
        if (tab == 3) {
            Changes()
            return
        }
        val index = if (tab == 0) 0 else 1
        val listKey = if (index == 0) "pages" else "news"
        val title = listTitles[index].trim()
        val date = listDates[index].trim()
        val filtering = title.isNotEmpty() || date.isNotEmpty()
        val listState = rememberLazyListState()
        val rows = ArrayList<PageRow>()
        fun collect(collection: JSONArray, depth: Int, prefix: String) {
            for (position in 0 until collection.length()) {
                val record = collection.getJSONObject(position)
                val path = prefix + record.optString("slug")
                if ((title.isEmpty() || listOf("title", "menuTitle").any { record.optString(it).contains(title, ignoreCase = true) })
                    && record.optString("date").startsWith(date)) rows.add(PageRow(record, collection, position, depth, path))
                if (index == 0) collect(array(record, "children"), depth + 1, "$path/")
            }
        }
        project?.optJSONArray(listKey)?.let { collect(it, 0, "") }
        LazyColumn(state = listState) {
            item(key = "filters") {
                Column(Modifier.fillMaxWidth().padding(horizontal = 16.dp), verticalArrangement = Arrangement.spacedBy(8.dp)) {
                    OutlinedTextField(listTitles[index], { listTitles[index] = it }, singleLine = true,
                        label = { Text(ui("Search titles")) }, modifier = Modifier.fillMaxWidth())
                    OutlinedTextField(listDates[index], { listDates[index] = it }, singleLine = true,
                        label = { Text(ui("Date (YYYY-MM or YYYY-MM-DD)")) }, modifier = Modifier.fillMaxWidth())
                    if (filtering) TextButton(onClick = { listTitles[index] = ""; listDates[index] = "" }) { Text(ui("Clear filters")) }
                }
            }
            if (filtering && rows.isEmpty()) item { Text(ui("No matching items."), Modifier.padding(16.dp)) }
            items(rows.size, key = { rows[it].record.getString("id") }) { position ->
                val row = rows[position]
                key(revision) {
                    RowEntry(row.record, row.collection, row.index, if (index == 0) "page" else "news", row.depth,
                        if (index == 0) row.path else null, allowMove = !filtering, showDate = true)
                }
                HorizontalDivider(thickness = 0.5.dp)
            }
            if (index == 1) item { OutlinedButton(onClick = { generate(true, path = "${newsPath()}/index.html") }, Modifier.padding(16.dp)) { Text(ui("Latest three news items")) } }
        }
    }

    @Composable
    private fun HostingTools() {
            Column(Modifier.padding(16.dp).verticalScroll(rememberScrollState()), verticalArrangement = Arrangement.spacedBy(16.dp)) {
                Card(colors = CardDefaults.cardColors(containerColor = if (hostingServer != null)
                    MaterialTheme.colorScheme.primaryContainer else MaterialTheme.colorScheme.surfaceVariant),
                    modifier = Modifier.fillMaxWidth()) {
                    Column(Modifier.padding(16.dp), verticalArrangement = Arrangement.spacedBy(8.dp)) {
                        Text(ui(if (hostingServer != null) "Hosting configured" else "No hosting added"),
                            style = MaterialTheme.typography.headlineSmall)
                        hostingServer?.let { server ->
                            Text(server)
                            Text("Destination: $hostingDirectory")
                            Text(ui("This connection is only for optional hosting tools. Saving publishes through the shared server."))
                        } ?: Text(ui("Import your hosting setup QR. Pictures are decoded on this phone, not uploaded."))
                        if (hostingStatus.isNotEmpty()) Text(ui(hostingStatus))
                    }
                }
                Text(ui(if (hostingServer == null) "Add hosting" else "Replace hosting"), style = MaterialTheme.typography.titleMedium)
                Button(onClick = { invitationQRScan = false; qrPicker.launch(PickVisualMediaRequest(ActivityResultContracts.PickVisualMedia.ImageOnly)) }, enabled = !busy) {
                    Text(ui("Read QR from picture"))
                }
                Button(onClick = { invitationQRScan = false; photographQR() }, enabled = !busy) {
                    Text(ui("Take a QR picture"))
                }
                OutlinedButton(onClick = { manualHosting = !manualHosting }, enabled = !busy) {
                    Text(ui(if (manualHosting) "Hide manual entry" else "Enter hosting manually"))
                }
                if (manualHosting) ManualHostingForm()
                OutlinedButton(onClick = {
                    worker.execute {
                        runCatching { hosting.remove() }.fold(
                            onSuccess = { runOnUiThread {
                                loadPublishingSettings(JSONObject())
                                hostingStatus = "Hosting credentials removed."
                            } },
                            onFailure = { runOnUiThread { hostingStatus = "Cannot remove hosting credentials." } })
                    }
                }, enabled = !busy && hostingServer != null) { Text(ui("Forget hosting")) }
                if (advancedUI) {
                    OutlinedTextField(value = publicPathPrefix, onValueChange = { publicPathPrefix = it },
                        label = { Text(ui("Public URL prefix (optional)")) }, singleLine = true, enabled = !busy && hostingServer != null,
                        keyboardOptions = KeyboardOptions(capitalization = KeyboardCapitalization.None),
                        modifier = Modifier.fillMaxWidth())
                    OutlinedTextField(value = uploadSubfolder, onValueChange = { uploadSubfolder = it },
                        label = { Text(ui("Upload subfolder (optional)")) }, singleLine = true, enabled = !busy && hostingServer != null,
                        keyboardOptions = KeyboardOptions(capitalization = KeyboardCapitalization.None),
                        modifier = Modifier.fillMaxWidth())
                    Text(ui("Use / for a website at the domain root, or /site/ for a website under that path. The upload subfolder is relative to the QR's destination; leave it blank to publish directly there. A blank public prefix uses relative website links."))
                    Button(onClick = ::savePublishingSettings, enabled = ready && !busy && hostingServer != null && publishingSettingsChanged()) {
                        Text(ui("Save publishing settings"))
                    }
                }
                if (busy) CircularProgressIndicator()
                Text(ui("Credentials and trusted SFTP keys are encrypted with Android Keystore. FTPS validates the server certificate; SFTP requires a trusted server key."))
            }
    }

    @Composable
    private fun ManualHostingForm() {
        Column(verticalArrangement = Arrangement.spacedBy(8.dp)) {
            Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                for ((protocol, port) in listOf("sftp" to "22", "ftps" to "21", "ftp" to "21")) {
                    FilterChip(selected = manualProtocol == protocol, enabled = !busy, onClick = {
                        manualProtocol = protocol; manualPort = port
                    }, label = { Text(protocol.uppercase(java.util.Locale.ROOT)) })
                }
            }
            val plain = KeyboardOptions(capitalization = KeyboardCapitalization.None, autoCorrectEnabled = false)
            OutlinedTextField(value = manualHost, onValueChange = { manualHost = it }, label = { Text(ui("Server host")) },
                singleLine = true, enabled = !busy, keyboardOptions = plain.copy(keyboardType = KeyboardType.Uri), modifier = Modifier.fillMaxWidth())
            OutlinedTextField(value = manualPort, onValueChange = { manualPort = it }, label = { Text(ui("Port")) },
                singleLine = true, enabled = !busy, keyboardOptions = plain.copy(keyboardType = KeyboardType.Number), modifier = Modifier.fillMaxWidth())
            OutlinedTextField(value = manualUsername, onValueChange = { manualUsername = it }, label = { Text(ui("Username")) },
                singleLine = true, enabled = !busy, keyboardOptions = plain, modifier = Modifier.fillMaxWidth())
            OutlinedTextField(value = manualPassword, onValueChange = { manualPassword = it }, label = { Text(ui("Password")) },
                singleLine = true, enabled = !busy, visualTransformation = PasswordVisualTransformation(),
                keyboardOptions = plain.copy(keyboardType = KeyboardType.Password), modifier = Modifier.fillMaxWidth())
            OutlinedTextField(value = manualDirectory, onValueChange = { manualDirectory = it }, label = { Text(ui("Destination folder, such as /public_html")) },
                singleLine = true, enabled = !busy, keyboardOptions = plain.copy(keyboardType = KeyboardType.Uri), modifier = Modifier.fillMaxWidth())
            Button(onClick = ::saveManualHosting, enabled = ready && !busy) { Text(ui("Save hosting")) }
        }
    }

    @Composable
    private fun SignIn() {
        var server by remember { mutableStateOf(getPreferences(MODE_PRIVATE).getString("shared-server", "") ?: "") }
        var username by remember { mutableStateOf("") }
        var password by remember { mutableStateOf("") }
        LaunchedEffect(joinedAccount) {
            joinedAccount?.let { (address, account) -> server = address; username = account; joinedAccount = null }
        }
        val inviteServer = if (joining && invitationLink.isNotBlank()) {
            runCatching { SharedApi.invitation(invitationLink).first.address }.getOrNull()
        } else null
        Column(Modifier.fillMaxSize().padding(16.dp).verticalScroll(rememberScrollState()), verticalArrangement = Arrangement.spacedBy(12.dp)) {
            Text("Webeasy", style = MaterialTheme.typography.headlineMedium)
            if (joining) {
                OutlinedTextField(invitationLink, { invitationLink = it }, label = { Text("Paste invitation link") }, singleLine = true,
                    keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Uri), enabled = !busy)
                OutlinedButton(onClick = { invitationQRScan = true; photographQR() }, enabled = !busy) { Text("Take a QR picture") }
                OutlinedButton(onClick = {
                    invitationQRScan = true
                    qrPicker.launch(PickVisualMediaRequest(ActivityResultContracts.PickVisualMedia.ImageOnly))
                }, enabled = !busy) { Text("Read QR from picture") }
                inviteServer?.let { Text("Join $it") }
            } else {
                OutlinedTextField(server, { server = it }, label = { Text("Server HTTPS URL") }, singleLine = true,
                    keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Uri), enabled = !busy)
                OutlinedTextField(username, { username = it }, label = { Text("Username") }, singleLine = true,
                    keyboardOptions = KeyboardOptions(capitalization = KeyboardCapitalization.None), enabled = !busy)
            }
            OutlinedTextField(password, { password = it }, label = { Text(if (joining) "Choose a password" else "Password") },
                visualTransformation = PasswordVisualTransformation(), singleLine = true,
                keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Password), enabled = !busy)
            Button(onClick = {
                signIn(server, username, password, invitationLink.takeIf { joining }); password = ""
            }, enabled = !busy && password.isNotEmpty() && (if (joining) inviteServer != null else server.isNotBlank() && username.isNotBlank())) {
                Text(if (joining) "Accept invitation" else "Sign in")
            }
            TextButton(onClick = { joining = !joining; invitationLink = ""; password = ""; status = "" }, enabled = !busy) {
                Text(if (joining) "Back to sign in" else "Accept an invitation")
            }
            val contact = runCatching { SharedApi(if (joining) inviteServer.orEmpty() else server) }.getOrNull()
            if (contact != null) {
                var showContact by remember(contact.address) { mutableStateOf(false) }
                TextButton(onClick = { showContact = true }) { Text(ui("Support and privacy")) }
                if (showContact) AlertDialog(onDismissRequest = { showContact = false },
                    title = { Text(ui("Support and privacy")) },
                    text = { Column { ContactLinks(contact.address) } },
                    confirmButton = { TextButton(onClick = { showContact = false }) { Text(ui("Done")) } })
            }
            if (busy) CircularProgressIndicator()
            if (status.isNotEmpty()) Text(status)
        }
    }

    private fun signIn(server: String, username: String, password: String, invitation: String?) {
        busy = true; status = ""
        worker.execute {
            var remote: ContentStore? = null
            var api: SharedApi? = null
            var joinedUsername: String? = null
            runCatching {
                val invite = invitation?.let { SharedApi.invitation(it) }
                val shared = invite?.first ?: SharedApi(server)
                api = shared
                if (invite == null) shared.signIn(username.trim(), password)
                else joinedUsername = shared.accept(invite.second, password)
                val connected = ContentStore(this, shared)
                remote = connected
                val content = connected.project()
                val examples = currentCatalog(connected)
                val published = connected.publishedSnapshot()
                runOnUiThread {
                    sessionStore = connected
                    role = shared.role
                    getPreferences(MODE_PRIVATE).edit().putString("shared-server", shared.address).apply()
                    invitationLink = ""; joining = false
                    drafts.markSaved(drafts.capture(content))
                    savedContent = content.toString(); publishedContent = published
                    project = content; catalog = examples
                    savedMark = revision
                    status = "Connected to the shared site."
                    busy = false
                }
            }.onFailure { error ->
                remote?.close(); api?.signOut()
                runOnUiThread {
                    val account = joinedUsername
                    val address = api?.address
                    if (account != null && address != null) {
                        joinedAccount = address to account
                        invitationLink = ""; joining = false
                        status = "Account created. Sign in as $account to retry loading the site."
                    } else status = error.message ?: "Cannot connect to Webeasy."
                    busy = false
                }
            }
        }
    }

    private fun signOut() {
        if (busy) return
        val previous = store
        clearSession("")
        worker.execute { previous.api.signOut(); previous.close() }
    }

    private fun deleteAccount(successMessage: String) {
        if (busy) return
        val previous = store
        busy = true
        worker.execute {
            val result = runCatching { previous.api.deleteAccount() }
            if (result.isSuccess) previous.close()
            runOnUiThread {
                busy = false
                if (result.isSuccess) clearSession(successMessage)
                else status = result.exceptionOrNull()?.message ?: "Cannot delete your account."
            }
        }
    }

    private fun clearSession(message: String) {
        sessionStore = null
        screens.clear(); automaticSlugs.clear()
        project = null; catalog = null; role = ""; status = message
        savedContent = null; publishedContent = null
        drafts.markSaved(ContentDrafts.Snapshot(emptyMap(), null))
        ready = false
        tab = 0
        for (index in listTitles.indices) { listTitles[index] = ""; listDates[index] = "" }
    }

    @Composable
    private fun ContactLinks(address: String) {
        val api = remember(address) { SharedApi(address) }
        val uriHandler = LocalUriHandler.current
        var links by remember(address) { mutableStateOf<JSONObject?>(null) }
        LaunchedEffect(address) {
            links = withContext(Dispatchers.IO) { runCatching { api.json("contact.json") }.getOrNull() }
        }
        fun open(url: String) {
            if (runCatching { uriHandler.openUri(url) }.isFailure) {
                status = "No app could open this link."
            }
        }
        links?.optString("email")?.takeIf { it.isNotBlank() }?.let { email ->
            TextButton(onClick = { open(Uri.fromParts("mailto", email, null).toString()) }) { Text(ui("Email support")) }
        }
        links?.optString("privacy")?.takeIf { value ->
            val url = Uri.parse(value)
            url.scheme == "https" && !url.host.isNullOrBlank()
        }?.let { url ->
            TextButton(onClick = { open(url) }) { Text(ui("Privacy policy")) }
        }
        TextButton(onClick = { open(api.contactPage) }) { Text(ui("Open contact page")) }
    }

    @Composable
    private fun Users() {
        Column(Modifier.padding(16.dp).verticalScroll(rememberScrollState()), verticalArrangement = Arrangement.spacedBy(16.dp)) {
            var users by remember { mutableStateOf<JSONObject?>(null) }
            var remove by remember { mutableStateOf<String?>(null) }
            var inviteRole by remember { mutableStateOf("editor") }
            val admin = ui("Admin")
            val editor = ui("Editor")
            val viewer = ui("Viewer")
            fun roleLabel(role: String) = when (role) { "admin" -> admin; "editor" -> editor; else -> viewer }
            fun refresh(operation: (SharedApi) -> JSONObject = { it.users() }) {
                if (busy) return
                val api = store.api
                busy = true
                worker.execute {
                    val result = runCatching { operation(api) }
                    runOnUiThread {
                        busy = false
                        result.onSuccess { users = it }
                            .onFailure { status = it.message ?: "Cannot load users." }
                    }
                }
            }
            LaunchedEffect(Unit) { refresh() }
            Text(ui("Users"), style = MaterialTheme.typography.titleLarge)
            OutlinedButton(onClick = { refresh() }, enabled = !busy) { Text(ui("Refresh users")) }
            users?.let { accountList ->
                for (user in accountList.getJSONArray("users").records()) {
                    val name = user.getString("username")
                    val userRole = user.getString("role")
                    key(name) {
                        Text(name, style = MaterialTheme.typography.titleMedium)
                        if (name == accountList.getString("currentUser")) Text(roleLabel(userRole))
                        else {
                            var expanded by remember { mutableStateOf(false) }
                            Box {
                                OutlinedButton(onClick = { expanded = true }, enabled = !busy) { Text(roleLabel(userRole)) }
                                DropdownMenu(expanded = expanded, onDismissRequest = { expanded = false }) {
                                    for (choice in listOf("admin", "editor", "viewer")) {
                                        DropdownMenuItem(text = { Text(roleLabel(choice)) }, onClick = {
                                            expanded = false
                                            if (choice != userRole) refresh { it.updateUser(name, choice) }
                                        })
                                    }
                                }
                            }
                            TextButton(onClick = { remove = name }, enabled = !busy) { Text(ui("Remove user")) }
                        }
                        HorizontalDivider()
                    }
                }
            }
            remove?.let { name ->
                AlertDialog(onDismissRequest = { remove = null }, title = { Text(ui("Remove user?")) },
                    text = { Text(name + "\n" + ui("This removes site access and signs the user out on all devices.")) },
                    confirmButton = { TextButton(onClick = { remove = null; refresh { it.updateUser(name, null) } }) { Text(ui("Remove user")) } },
                    dismissButton = { TextButton(onClick = { remove = null }) { Text(ui("Cancel")) } })
            }
            Text(ui("Invite user"), style = MaterialTheme.typography.titleMedium)
            var username by remember { mutableStateOf("") }
            var issuedLink by remember { mutableStateOf<String?>(null) }
            var qr by remember { mutableStateOf<android.graphics.Bitmap?>(null) }
            OutlinedTextField(username, { username = it }, label = { Text(ui("Username")) }, singleLine = true, enabled = !busy)
            Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                for (choice in listOf("editor", "viewer")) {
                    FilterChip(selected = inviteRole == choice, onClick = { inviteRole = choice },
                        label = { Text(roleLabel(choice)) }, enabled = !busy)
                }
            }
            OutlinedButton(onClick = {
                val account = username.trim()
                val access = inviteRole
                busy = true
                worker.execute {
                    runCatching { store.api.invite(account, access) }.fold(onSuccess = { invitation -> runOnUiThread {
                        busy = false; username = ""; qr = null; issuedLink = invitation
                        generator.evaluateJavascript("window.WebeasyGenerator.invitationQR(${JSONObject.quote(invitation)})") { response ->
                            val image = runCatching {
                                val result = JSONObject(JSONTokener(response).nextValue() as String)
                                val png = android.util.Base64.decode(result.getString("png"), android.util.Base64.DEFAULT)
                                BitmapFactory.decodeByteArray(png, 0, png.size)
                            }.getOrNull()
                            if (issuedLink == invitation) qr = image
                        }
                    } }, onFailure = { error -> runOnUiThread { busy = false; status = error.message ?: "Cannot create invitation." } })
                }
            }, enabled = ready && !busy && username.isNotBlank()) { Text(ui("Create invitation")) }
            issuedLink?.let { link ->
                AlertDialog(onDismissRequest = { issuedLink = null; qr = null },
                    title = { Text("Webeasy invitation") },
                    text = {
                        Column {
                            qr?.let { Image(it.asImageBitmap(), "Invitation QR code", Modifier.fillMaxWidth().aspectRatio(1f)) }
                            Text("Scan in Webeasy or share the link. It expires after 24 hours or after one use.")
                        }
                    },
                    confirmButton = {
                        Button(onClick = {
                            val send = Intent(Intent.ACTION_SEND).apply {
                                type = "text/plain"
                                putExtra(Intent.EXTRA_TEXT, link)
                            }
                            startActivity(Intent.createChooser(send, "Share Webeasy invitation"))
                        }) { Text("Share link") }
                    },
                    dismissButton = { TextButton(onClick = { issuedLink = null; qr = null }) { Text("Done") } })
            }
        }
    }

    @Composable
    private fun Settings() {
        Column(Modifier.padding(16.dp).verticalScroll(rememberScrollState()), verticalArrangement = Arrangement.spacedBy(16.dp)) {
            var confirmSignOut by remember { mutableStateOf(false) }
            OutlinedButton(onClick = { if (revision != savedMark) confirmSignOut = true else signOut() }, enabled = !busy) {
                Text("Sign out")
            }
            if (confirmSignOut) AlertDialog(onDismissRequest = { confirmSignOut = false }, title = { Text("Discard unsaved changes?") },
                confirmButton = { Button(onClick = { confirmSignOut = false; signOut() }) { Text("Sign out") } },
                dismissButton = { OutlinedButton(onClick = { confirmSignOut = false }) { Text("Cancel") } })
            var confirmDeleteAccount by remember { mutableStateOf(false) }
            val deletedMessage = ui("Your account was deleted.")
            TextButton(onClick = { confirmDeleteAccount = true }, enabled = !busy) {
                Text(ui("Delete account"), color = if (busy) Color.Unspecified else MaterialTheme.colorScheme.error)
            }
            if (confirmDeleteAccount) AlertDialog(onDismissRequest = { confirmDeleteAccount = false },
                title = { Text(ui("Delete your account?")) },
                text = { Text(ui(if (revision != savedMark)
                    "Your account will be permanently deleted and unsaved changes will be lost. The shared website will stay online."
                else "Your account will be permanently deleted and signed out on all devices. The shared website will stay online.")) },
                confirmButton = { TextButton(onClick = { confirmDeleteAccount = false; deleteAccount(deletedMessage) }) {
                    Text(ui("Delete account"), color = MaterialTheme.colorScheme.error)
                } },
                dismissButton = { TextButton(onClick = { confirmDeleteAccount = false }) { Text(ui("Cancel")) } })
            Text(ui("Support and privacy"), style = MaterialTheme.typography.titleMedium)
            ContactLinks(store.api.address)
            Text(ui("Editor mode"), style = MaterialTheme.typography.titleMedium)
            Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                for ((advanced, name) in listOf(false to "Simple", true to "Advanced")) {
                    FilterChip(selected = advancedUI == advanced, enabled = !busy, onClick = {
                        advancedUI = advanced
                        getSharedPreferences("editor-ui", MODE_PRIVATE).edit().putBoolean("advanced", advanced).apply()
                    }, label = { Text(ui(name)) })
                }
            }
            Text(ui("Simple hides sections, covers, template loading, the upload subfolder, and the public URL prefix. Advanced shows all options."))
            var newsLabel by remember { mutableStateOf(project?.optString("newsLabel") ?: "") }
            OutlinedTextField(value = newsLabel, onValueChange = {
                newsLabel = it.take(40); project?.put("newsLabel", newsLabel); changed()
            }, enabled = ready && !busy && project != null, singleLine = true, label = { Text(ui("News section name (for example Journal or Blog)")) })
            Text(ui("Website language"), style = MaterialTheme.typography.titleMedium)
            val language = revision.let { project?.optString("language", "en") ?: "en" }
            Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                for ((code, name) in listOf("en" to "English", "nb" to "Norsk")) {
                    FilterChip(selected = language == code, enabled = ready && !busy && project != null, onClick = {
                        project?.put("language", code); changed()
                    }, label = { Text(name) })
                }
            }
            OutlinedButton(onClick = { screens.add(Screen("templates")) }, enabled = ready && !busy) { Text(ui("Templates")) }
            if (advancedUI) {
                OutlinedButton(onClick = { screens.add(Screen("hosting")) }, enabled = !busy) { Text(ui("Hosting tools")) }
                OutlinedButton(onClick = { screens.add(Screen("customization")) }, enabled = ready && !busy) { Text(ui("Export / load templates and assets")) }
                OutlinedButton(onClick = { screens.add(Screen("backups")); refreshBackups() }, enabled = ready && !busy) { Text(ui("Backups")) }
            }
        }
    }

    private fun hostingFailure(error: Throwable, fallback: String, retry: () -> Unit) {
        busy = false
        if (error is HostKeyApproval) {
            pendingHostingAction = retry
            pendingHostKey = error
            status = "Confirm the SFTP server key before continuing."
        } else {
            pendingHostingAction = null
            status = error.message ?: fallback
        }
    }

    private fun directoryConnection(backups: Boolean = false): JSONObject {
        check(!publishingSettingsChanged()) { "Save publishing settings first." }
        val connection = hosting.load() ?: error("Add hosting first.")
        return if (backups) SitePublisher.privateBackupConnection(connection, backupDirectory) else connection
    }

    @Composable
    private fun Customizations() {
        if (!advancedUI) return
        Column(Modifier.padding(16.dp).verticalScroll(rememberScrollState()), verticalArrangement = Arrangement.spacedBy(16.dp)) {
            Text(ui("Templates and website assets"), style = MaterialTheme.typography.titleLarge)
            Text(ui("Export to the configured hosting destination, edit its webeasy_templates and assets folders, then load them back. Loading replaces the current customization as a complete batch."))
            Text("Hosting directory: $hostingDirectory${if (uploadSubfolder.isNotEmpty()) "/$uploadSubfolder" else ""}")
            OutlinedButton(onClick = ::exportCustomization, enabled = ready && !busy && project != null && hostingServer != null && !publishingSettingsChanged()) {
                Text(ui("Export templates and assets to hosting"))
            }
            OutlinedButton(onClick = ::loadCustomization, enabled = ready && !busy && project != null && hostingServer != null && !publishingSettingsChanged()) {
                Text(ui("Load templates and assets from hosting"))
            }
            Text(ui("Website CSS, JavaScript, images and fonts can be customized. Native editor resources stay protected. Files are exported only when requested; normal publishing does not write template-source copies."))
            if (busy) CircularProgressIndicator()
        }
    }

    private fun exportCustomization() {
        if (!advancedUI || busy || project == null) return
        busy = true; status = "Exporting templates and website assets..."
        worker.execute {
            runCatching {
                SitePublisher.withDirectory(directoryConnection(), create = true) {
                    directoryTools.exportCustomization(it, store.customizationFiles())
                }
            }.fold(
                onSuccess = { runOnUiThread { busy = false; status = "Templates and website assets exported to hosting." } },
                onFailure = { runOnUiThread { hostingFailure(it, "Cannot export customization.", ::exportCustomization) } })
        }
    }

    private fun loadCustomization() {
        if (!advancedUI || busy || catalog == null || project == null || !ready) return
        busy = true; status = "Loading templates and website assets..."
        val current = catalog!!
        val paths = buildList {
            for (group in listOf("templates", "components")) current.getJSONArray(group).records().forEach {
                add("webeasy_templates/$group/${it.getString("id")}.html")
            }
        }
        worker.execute {
            runCatching {
                SitePublisher.withDirectory(directoryConnection()) { directoryTools.loadCustomization(it, paths) }
            }.fold(onSuccess = { loaded -> runOnUiThread {
                val input = JSONObject().put("catalog", current).put("sources", loaded.sources).put("project", project)
                generator.evaluateJavascript("window.WebeasyGenerator.loadTemplates(${JSONObject.quote(input.toString())})") { response ->
                    val updated = runCatching {
                        val result = JSONObject(JSONTokener(response).nextValue() as String)
                        check(!result.has("error")) { result.getString("error") }
                        result.getJSONObject("catalog")
                    }
                    if (updated.isFailure) {
                        busy = false; status = "Customization not loaded: ${updated.exceptionOrNull()?.message} Current customization is unchanged."
                    } else worker.execute {
                        runCatching { store.saveCustomization(loaded.sources, loaded.assets) }.fold(
                            onSuccess = { runOnUiThread {
                                catalog = updated.getOrThrow(); busy = false
                                status = "Templates and website assets loaded and saved locally."
                            } },
                            onFailure = { runOnUiThread { busy = false; status = "Cannot save customization. Current customization is unchanged." } })
                    }
                }
            } }, onFailure = { runOnUiThread { hostingFailure(it, "Cannot read customization from hosting.", ::loadCustomization) } })
        }
    }

    @Composable
    private fun Backups() {
        if (!advancedUI) return
        LazyColumn(contentPadding = PaddingValues(16.dp), verticalArrangement = Arrangement.spacedBy(16.dp)) {
            item {
                Text(ui("Database and media backups"), style = MaterialTheme.typography.titleLarge)
                Text(ui("Backups contain saved SQLite content, customizations and stored media, not hosting credentials. Save current edits first. Each backup gets a UTC datetime directory."))
                Text(ui("Backups use the same hosting connection, in an existing private server directory outside the public website folder. The app cannot verify your web server's access rules."))
                OutlinedTextField(value = backupDirectory, onValueChange = {
                    backupDirectory = it; backups = emptyList(); pendingRestore = null; pendingHostingAction = null
                    getSharedPreferences("editor-ui", MODE_PRIVATE).edit().putString("hosting-backup-directory", it).apply()
                }, label = { Text(ui("Private server backup directory")) }, singleLine = true, enabled = !busy)
                OutlinedButton(onClick = ::createBackup, enabled = ready && !busy && backupDirectory.isNotBlank() && hostingServer != null && !publishingSettingsChanged()) { Text(ui("Back up database and media to hosting")) }
                OutlinedButton(onClick = ::refreshBackups, enabled = !busy && backupDirectory.isNotBlank() && hostingServer != null && !publishingSettingsChanged()) { Text(ui("Refresh hosting backups")) }
                Text(ui("After a successful backup, completed app-created backups older than 14 days are removed. Unrelated files and directories are kept."))
                if (busy) CircularProgressIndicator()
            }
            items(backups.size, key = { backups[it].directory.uri.toString() }) { index ->
                val backup = backups[index]
                Column(verticalArrangement = Arrangement.spacedBy(8.dp)) {
                    Text(backup.createdAt.toString(), style = MaterialTheme.typography.titleMedium)
                    Text("${backup.files.length()} files")
                    OutlinedButton(onClick = { pendingRestore = backup }, enabled = !busy) { Text(ui("Restore backup")) }
                }
            }
        }
    }

    private fun refreshBackups() {
        if (!advancedUI || busy || backupDirectory.isBlank() || hostingServer == null) return
        busy = true
        worker.execute {
            runCatching { SitePublisher.withDirectory(directoryConnection(backups = true)) { directoryTools.backups(it) } }.fold(
                onSuccess = { runOnUiThread { backups = it; busy = false } },
                onFailure = { runOnUiThread { backups = emptyList(); hostingFailure(it, "Cannot read hosting backups.", ::refreshBackups) } })
        }
    }

    private fun createBackup() {
        if (!advancedUI || busy || backupDirectory.isBlank() || !ready) return
        busy = true; status = "Backing up saved database and media..."
        worker.execute {
            runCatching {
                val snapshot = store.backupSnapshot()
                try {
                    SitePublisher.withDirectory(directoryConnection(backups = true)) {
                        directoryTools.backup(it, snapshot)
                        directoryTools.backups(it)
                    }
                } finally { snapshot.deleteRecursively() }
            }.fold(onSuccess = { runOnUiThread { backups = it; busy = false; status = "Backup created; older app-owned backups checked for cleanup." } },
                onFailure = { runOnUiThread { hostingFailure(it, "Cannot create hosting backup.", ::createBackup) } })
        }
    }

    private fun restoreBackup(backup: DirectoryTools.Backup) {
        if (!advancedUI || busy) return
        busy = true; status = "Validating and restoring backup..."
        worker.execute {
            runCatching {
                store.restoreOperation {
                    val snapshot = SitePublisher.withDirectory(directoryConnection(backups = true)) { root ->
                        val directory = root.findFile(backup.directory.name!!) ?: error("Backup no longer exists.")
                        check(directory.uri == backup.directory.uri) { "Hosting destination changed. Refresh backups first." }
                        directoryTools.restoreSnapshot(backup.copy(directory = directory))
                    }
                    try { store.restoreSnapshot(snapshot) } finally { snapshot.deleteRecursively() }
                    Triple(store.project(), currentCatalog(), store.publishedSnapshot())
                }
            }.fold(onSuccess = { (content, examples, published) -> runOnUiThread {
                project = content; catalog = examples
                savedContent = content.toString(); publishedContent = published
                drafts.markSaved(drafts.capture(content)); automaticSlugs.clear()
                screens.clear(); tab = 2; revision++; busy = false
                status = "Database, media and customizations restored. Hosting credentials unchanged."
            } }, onFailure = { runOnUiThread { hostingFailure(it, "Restore failed; current content was preserved.", { restoreBackup(backup) }) } })
        }
    }

    @Composable
    private fun Templates() {
        TemplateCatalogList(catalog, onSelect = { screens.add(Screen("template", it)) }) {
            if (advancedUI) {
                Column(Modifier.padding(16.dp), verticalArrangement = Arrangement.spacedBy(8.dp)) {
                    Button(onClick = ::loadServerTemplates, enabled = ready && !busy && project != null && hostingServer != null && !publishingSettingsChanged()) {
                        Text(ui("Load templates from server"))
                    }
                    Text(ui("Export templates and assets explicitly to hosting from Advanced settings, then load the edited HTML here."))
                    if (busy) CircularProgressIndicator()
                }
            }
        }
    }

    @Composable
    private fun TemplateSource(record: JSONObject) {
        Column(Modifier.fillMaxSize().padding(16.dp)) {
            OutlinedButton(onClick = {
                previewTemplate(record.getString("id"))
            }, enabled = ready && !busy) { Text(ui("Preview template")) }
            SelectionContainer(Modifier.weight(1f).verticalScroll(rememberScrollState())) {
                Text(record.getString("source"), fontFamily = FontFamily.Monospace, modifier = Modifier.fillMaxWidth())
            }
        }
    }
    private fun loadServerTemplates() {
        if (!ready || busy || project == null || catalog == null) return
        val destination = runCatching { hosting.load() }.getOrNull()
        if (destination == null) { status = "Import your hosting setup QR first."; return }
        busy = true
        status = "Loading templates from server..."
        val currentCatalog = catalog!!
        generator.evaluateJavascript("window.WebeasyGenerator.templates(${JSONObject.quote(currentCatalog.toString())})") { serialized ->
            val expected = runCatching {
                val result = JSONObject(JSONTokener(serialized).nextValue() as String)
                check(!result.has("error")) { result.getString("error") }
                result.getJSONObject("sources").keys().asSequence().toList()
            }
            if (expected.isFailure) {
                status = expected.exceptionOrNull()?.message ?: "Cannot list templates."; busy = false
                return@evaluateJavascript
            }
            worker.execute {
                runCatching { SitePublisher.loadTemplates(destination, expected.getOrThrow()) }.fold(
                    onSuccess = { sources -> runOnUiThread {
                        val input = JSONObject().put("catalog", currentCatalog).put("sources", sources).put("project", project)
                        generator.evaluateJavascript("window.WebeasyGenerator.loadTemplates(${JSONObject.quote(input.toString())})") { response ->
                            val updated = runCatching {
                                val result = JSONObject(JSONTokener(response).nextValue() as String)
                                check(!result.has("error")) { result.getString("error") }
                                result.getJSONObject("catalog")
                            }
                            if (updated.isFailure) {
                                status = "Templates not loaded: ${updated.exceptionOrNull()?.message} Local templates have not changed."
                                busy = false
                            } else worker.execute {
                                runCatching { store.saveTemplateSources(sources) }.fold(
                                    onSuccess = { runOnUiThread {
                                        catalog = updated.getOrThrow(); busy = false
                                        status = "Templates loaded and saved locally. Previews, exports and the next publish use them."
                                    } },
                                    onFailure = { runOnUiThread {
                                        status = "Cannot save templates. Local templates have not changed."; busy = false
                                    } })
                            }
                        }
                    } },
                    onFailure = { error -> runOnUiThread {
                        busy = false
                        if (error is HostKeyApproval) {
                            hostKeyForTemplates = true; pendingHostKey = error
                            status = "Confirm the SFTP server key before loading templates."
                        } else status = error.message ?: "Cannot load templates."
                    } })
            }
        }
    }

    private fun previewTemplate(id: String) {
        if (!ready || busy || catalog == null) return
        busy = true
        val input = JSONObject().put("catalog", catalog).put("id", id).put("media", project?.optJSONArray("media"))
        generator.evaluateJavascript("window.WebeasyGenerator.previewTemplate(${JSONObject.quote(input.toString())})") { serialized ->
            val result = runCatching {
                val output = JSONObject(JSONTokener(serialized).nextValue() as String)
                check(!output.has("error")) { output.getString("error") }
                output
            }
            if (result.isFailure) {
                status = result.exceptionOrNull()?.message ?: "Cannot preview template."; busy = false
                return@evaluateJavascript
            }
            worker.execute {
                runCatching {
                    val output = result.getOrThrow()
                    store.prepareSite(output.getJSONArray("files"), output.getJSONArray("referencedMedia"))
                }.fold(onSuccess = { directory -> runOnUiThread {
                    busy = false
                    screens.add(Screen("preview", url = "$base/preview/index.html", directory = directory))
                } }, onFailure = { runOnUiThread {
                    busy = false; status = it.message ?: "Cannot preview template."
                } })
            }
        }
    }

    private suspend fun contentChanges(published: Boolean): JSONArray? {
        val baseline = (if (published) publishedContent else savedContent) ?: return null
        val input = JSONObject().put("before", JSONObject(baseline)).put("after", project)
        return suspendCancellableCoroutine { continuation ->
            generator.evaluateJavascript("window.WebeasyGenerator.changes(${JSONObject.quote(input.toString())})") { serialized ->
                if (continuation.isActive) continuation.resumeWith(runCatching {
                    val output = JSONObject(JSONTokener(serialized).nextValue() as String)
                    check(!output.has("error")) { output.getString("error") }
                    output.getJSONArray("changes")
                })
            }
        }
    }

    @Composable
    private fun Changes() {
        var published by remember { mutableStateOf(false) }
        var changes by remember { mutableStateOf(JSONArray()) }
        var message by remember { mutableStateOf("") }
        var loading by remember { mutableStateOf(false) }
        LaunchedEffect(published, revision, savedContent, publishedContent, ready, busy) {
            changes = JSONArray()
            loading = false
            message = ""
            if (!ready || busy) {
                message = "Wait for the current operation to finish."
                return@LaunchedEffect
            }
            loading = true
            try {
                val result = contentChanges(published)
                changes = result ?: JSONArray()
                message = if (result == null)
                    "No published snapshot recorded yet. Publish successfully from this version to start tracking unpublished changes."
                else if (result.length() == 0)
                    if (published) "No unpublished content changes." else "No unsaved content changes."
                else ""
            } catch (error: Exception) {
                if (error is CancellationException) throw error
                message = error.message ?: "Cannot compare content."
            }
            loading = false
        }
        LazyColumn(Modifier.fillMaxSize(), contentPadding = PaddingValues(16.dp), verticalArrangement = Arrangement.spacedBy(16.dp)) {
            item {
                Text(ui("Show changes"), style = MaterialTheme.typography.headlineSmall)
                Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                    FilterChip(selected = !published, onClick = { published = false }, label = { Text(ui("Unsaved")) })
                    FilterChip(selected = published, onClick = { published = true }, label = { Text(ui("Unpublished")) })
                }
                Text(ui(if (published)
                    "Current content compared with the last successful publish recorded on this device. This does not inspect the server."
                else "Current content compared with the last local save."))
                Text(ui("Content changes only; hosting settings are not included."))
                if (loading) CircularProgressIndicator()
                if (message.isNotEmpty()) Text(ui(message))
            }
            items(changes.length(), key = { changes.getJSONObject(it).getString("id") }) { index ->
                val change = changes.getJSONObject(index)
                val isPageOrNews = change.optString("kind") in listOf("Page", "News")
                Column(verticalArrangement = Arrangement.spacedBy(8.dp)) {
                    Text(change.getString("title"), style = MaterialTheme.typography.titleLarge)
                    Text(ui(change.getString("status")), style = MaterialTheme.typography.titleMedium)
                    if (isPageOrNews) {
                        SelectionContainer { Text("ID: ${change.getString("id")}", fontFamily = FontFamily.Monospace) }
                    }
                    change.getJSONArray("fields").records().forEach { field ->
                        Text(ui(field.getString("name")), style = MaterialTheme.typography.titleMedium)
                        if (isPageOrNews && change.getString("status") != "Changed") {
                            val value = field.getString(if (change.getString("status") == "Added") "after" else "before")
                            SelectionContainer { Text(value.ifEmpty { "(empty)" }, fontFamily = FontFamily.Monospace) }
                        } else {
                            Text(ui("Before"))
                            SelectionContainer { Text(field.getString("before").ifEmpty { "(empty)" }, fontFamily = FontFamily.Monospace) }
                            Text(ui("After"))
                            SelectionContainer { Text(field.getString("after").ifEmpty { "(empty)" }, fontFamily = FontFamily.Monospace) }
                        }
                    }
                    HorizontalDivider()
                }
            }
        }
    }

    private class PageRow(val record: JSONObject, val collection: JSONArray, val index: Int, val depth: Int, val path: String)

    @OptIn(ExperimentalLayoutApi::class)
    @Composable
    private fun RowEntry(record: JSONObject, collection: JSONArray, index: Int, kind: String, depth: Int = 0, path: String? = null,
                         allowMove: Boolean = true, showDate: Boolean = false) {
        var confirmRemove by remember(record.getString("id")) { mutableStateOf(false) }
        val label = if (kind == "page") record.optString("menuTitle", "Page")
            else record.optString("title").ifEmpty { record.optString("heading").ifEmpty { "Aside" } }
        if (confirmRemove) AlertDialog(onDismissRequest = { confirmRemove = false },
            title = { Text(ui("Remove this item?")) }, text = { Text(label) },
            confirmButton = { Button(onClick = { confirmRemove = false; collection.remove(index); changed() }) { Text(ui("Remove")) } },
            dismissButton = { OutlinedButton(onClick = { confirmRemove = false }) { Text(ui("Cancel")) } })
        Row(Modifier.fillMaxWidth().clickable { screens.add(Screen(kind, record)) }
            .padding(start = 16.dp, end = 8.dp), verticalAlignment = Alignment.CenterVertically) {
            Column(Modifier.weight(1f).padding(start = 12.dp * depth.coerceAtMost(3))) {
                Text(label, maxLines = 2, overflow = TextOverflow.Ellipsis)
                if (path != null) Text(path, maxLines = 1, overflow = TextOverflow.Ellipsis, style = MaterialTheme.typography.bodySmall,
                    color = MaterialTheme.colorScheme.onSurfaceVariant)
                if (showDate && record.optString("date").isNotBlank()) {
                    Text(record.optString("date"), color = MaterialTheme.colorScheme.onSurfaceVariant)
                }
            }
            TextButton(onClick = { confirmRemove = true }, contentPadding = PaddingValues(horizontal = 8.dp)) { Text(ui("Remove")) }
            if (allowMove) TextButton(onClick = {
                if (index > 0) {
                    val previous = collection.getJSONObject(index - 1)
                    collection.put(index - 1, record); collection.put(index, previous); changed()
                }
            }, enabled = index > 0, contentPadding = PaddingValues(horizontal = 8.dp)) { Text(ui("Move up")) }
        }
    }

    @OptIn(ExperimentalMaterial3Api::class)
    @Composable
    private fun RecordForm(screen: Screen, @Suppress("UNUSED_PARAMETER") revision: Int) {
        val record = screen.record!!
        var dateDialog by remember(record.getString("id")) { mutableStateOf(false) }
        var layoutDialog by remember(record.getString("id")) { mutableStateOf(false) }
        val layouts = catalog?.getJSONArray("templates")?.records()?.filter { it.optBoolean("pageLayout") } ?: emptyList()
        LazyColumn(contentPadding = PaddingValues(16.dp), verticalArrangement = Arrangement.spacedBy(16.dp)) {
            if (screen.kind in listOf("page", "news")) {
                item { NativeText(record, "title", "Title", screen.kind) }
                if (screen.kind == "page") {
                    item { NativeText(record, "menuTitle", "Menu title", screen.kind) }
                    item { NativeText(record, "subtitle", "Secondary title (optional)", screen.kind) }
                    item { NativeText(record, "author", "Author (optional)", screen.kind) }
                    item {
                        val selected = record.optString("templateId", "page")
                        OutlinedButton(onClick = { layoutDialog = true }) {
                            Text("Page layout: ${layouts.find { it.getString("id") == selected }?.getString("title") ?: selected}")
                        }
                    }
                    item {
                        val current = project!!.optString("homePageId") == record.getString("id")
                        OutlinedButton(onClick = { project!!.put("homePageId", record.getString("id")); changed() }, enabled = !current) {
                            Text(ui(if (current) "Current homepage" else "Use as homepage"))
                        }
                    }
                }
                item { NativeText(record, "slug", "Slug", screen.kind) }
                item { OutlinedButton(onClick = { dateDialog = true }) { Text("Date: ${record.getString("date")}") } }
            } else item { NativeText(record, "heading", if (screen.kind == "aside") "Heading (optional)" else "Heading") }
            if (screen.kind == "section") item { NativeText(record, "subheading", "Subheading (optional)") }
            if (advancedUI && screen.kind in listOf("page", "news")) item {
                Column(verticalArrangement = Arrangement.spacedBy(8.dp)) {
                    Text(ui("Cover image (optional)"), style = MaterialTheme.typography.titleMedium)
                    val coverId = record.optString("coverMediaId")
                    val media = project?.getJSONArray("media")?.records()?.find { it.getString("id") == coverId }
                    if (media != null) { Text(media.getString("filename")); CoverPreview(media.getString("filename")) }
                    OutlinedButton(onClick = { pendingMediaDetails = PendingMediaDetails("cover", "image", null, record) }, enabled = !busy) {
                        Text(ui(if (coverId.isEmpty()) "Add cover image" else "Replace cover image"))
                    }
                    if (coverId.isNotEmpty()) {
                        NativeText(record, "coverAlt", "Cover alternative text")
                        OutlinedButton(onClick = { record.put("coverMediaId", "").put("coverAlt", ""); changed() }, enabled = !busy) {
                            Text(ui("Remove cover image"))
                        }
                    }
                    Text(ui("Covers must be at least 1200 pixels wide. Optional resizing and JPEG quality are available."))
                }
            }
            item {
                Text(ui(if (screen.kind == "news") "Short content" else "Content"))
                OutlinedButton(onClick = {
                    screens.add(Screen("content", record, contentKey = if (screen.kind == "news") "shortContent" else "content"))
                }) { Text(ui(if (screen.kind == "news") "Edit short content" else "Edit content")) }
            }
            if (screen.kind == "news") item {
                Text(ui("Long content"))
                OutlinedButton(onClick = { screens.add(Screen("content", record, contentKey = "content")) }) { Text(ui("Edit long content")) }
            }
            val related = buildList {
                if (advancedUI && screen.kind in listOf("page", "news")) add(Triple("sections", "Sections", "section"))
                if (screen.kind != "aside") add(Triple("asides", "Asides", "aside"))
                if (screen.kind == "page") add(Triple("children", "Subpages", "page"))
            }
            related.forEach { (key, label, kind) ->
                item { Text(ui(label), style = MaterialTheme.typography.titleMedium) }
                val collection = array(record, key)
                items(collection.length(), key = { "$key-${collection.getJSONObject(it).getString("id")}" }) { index ->
                    RowEntry(collection.getJSONObject(index), collection, index, kind)
                }
                item { FilledTonalButton(onClick = {
                    val child = create(kind, collection); collection.put(child); changed(); screens.add(Screen(kind, child))
                }) { Text("Add ${if (key == "children") "subpage" else kind}") } }
            }
            if (screen.kind in listOf("page", "news")) item {
                OutlinedButton(onClick = { generate(true, path = if (screen.kind == "news")
                    "${newsPath()}/${record.getString("date")}/${record.getString("slug")}/index.html" else pagePath(record.getString("id"))) }) { Text(ui("Preview")) }
            }
        }
        if (layoutDialog) {
            AlertDialog(onDismissRequest = { layoutDialog = false }, title = { Text(ui("Page layout")) },
                text = { Column(verticalArrangement = Arrangement.spacedBy(8.dp)) { layouts.forEach { layout ->
                    OutlinedButton(onClick = { record.put("templateId", layout.getString("id")); changed(); layoutDialog = false },
                        modifier = Modifier.fillMaxWidth()) {
                        Text(ui(layout.getString("title")))
                    }
                } } },
                confirmButton = { OutlinedButton(onClick = { layoutDialog = false }) { Text(ui("Cancel")) } })
        }
        if (dateDialog) {
            val dateState = rememberDatePickerState(initialSelectedDateMillis = LocalDate.parse(record.getString("date")).atStartOfDay(ZoneOffset.UTC).toInstant().toEpochMilli())
            DatePickerDialog(onDismissRequest = { dateDialog = false },
                confirmButton = { Button(onClick = {
                    dateState.selectedDateMillis?.let { record.put("date", Instant.ofEpochMilli(it).atZone(ZoneOffset.UTC).toLocalDate().toString()); changed() }
                    dateDialog = false
                }) { Text(ui("Select")) } },
                dismissButton = { OutlinedButton(onClick = { dateDialog = false }) { Text(ui("Cancel")) } }) { DatePicker(state = dateState) }
        }
    }

    @Composable
    private fun CoverPreview(filename: String) {
        val bitmap = remember(filename) {
            runCatching {
                val file = File(store.mediaDirectory, filename)
                val bounds = android.graphics.BitmapFactory.Options().apply { inJustDecodeBounds = true }
                android.graphics.BitmapFactory.decodeFile(file.path, bounds)
                var sample = 1
                while (bounds.outWidth / sample > 1200) sample *= 2
                android.graphics.BitmapFactory.decodeFile(file.path, android.graphics.BitmapFactory.Options().apply { inSampleSize = sample })
            }.getOrNull()
        }
        if (bitmap != null) Image(bitmap.asImageBitmap(), null, Modifier.fillMaxWidth().heightIn(max = 240.dp), contentScale = ContentScale.Fit)
    }

    @Composable
    private fun NativeText(record: JSONObject, key: String, label: String, kind: String? = null) {
        RecordTextField(record, key, label, revision, onChange = {
            val id = record.getString("id")
            if (key == "slug") automaticSlugs.remove(id)
            val automatic = id in automaticSlugs && !drafts.isSaved(id)
            val (siblings, root) = if (automatic && kind != null) slugSiblings(record, kind) else emptyList<JSONObject>() to false
            ContentSlugs.update(record, kind, key, it, automatic, siblings, root)
            changed()
        })
    }

    private fun pagePath(id: String): String? {
        fun find(pages: JSONArray, prefix: String): String? {
            for (page in pages.records()) {
                val route = "$prefix${page.getString("slug")}/"
                if (page.getString("id") == id) return route + "index.html"
                find(array(page, "children"), route)?.let { return it }
            }
            return null
        }
        return project?.getJSONArray("pages")?.let { find(it, "") }
    }

    private fun generate(compile: Boolean, path: String? = null, export: Boolean = false, afterSave: (() -> Unit)? = null) {
        if (busy || !ready || project == null || (!compile && role == "viewer")) return
        if (!compile) resolveSlugConflicts()
        busy = true
        val savedRevision = revision
        val savedSnapshot = drafts.capture(project!!)
        val draft = project!!.toString()
        worker.execute {
            runCatching {
                if (!compile) {
                    val saved = store.save(JSONObject(draft)).toString()
                    runOnUiThread {
                        drafts.markSaved(savedSnapshot)
                        savedMark = savedRevision
                        automaticSlugs.removeAll(savedSnapshot.records.keys)
                        savedContent = saved
                        publishedContent = saved
                    }
                    null
                } else {
                    val result = store.render(JSONObject(draft))
                    val files = result.getJSONArray("files")
                    val media = result.getJSONArray("referencedMedia")
                    if (export) store.exportSite(files, media) else store.prepareSite(files, media)
                }
            }.fold(onSuccess = { file -> runOnUiThread {
                busy = false
                if (!compile) {
                    status = if (savedRevision == revision) "Saved and published." else "More recent changes remain unsaved."
                    if (savedRevision == revision) afterSave?.invoke()
                }
                else if (export && file != null) {
                    val uri = FileProvider.getUriForFile(this, "$packageName.exports", file)
                    startActivity(Intent.createChooser(Intent(Intent.ACTION_SEND).apply {
                        type = "application/zip"; putExtra(Intent.EXTRA_STREAM, uri); addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION)
                    }, getString(R.string.share_website)))
                    status = "Website snapshot ready to share."
                } else if (file != null) screens.add(Screen("preview", url = "$base/preview/${path ?: "index.html"}", directory = file))
            } }, onFailure = { runOnUiThread {
                busy = false
                status = it.message ?: "The operation failed."
            } })
        }
    }

    @Composable
    private fun RichField(record: JSONObject, key: String) {
        AndroidView(modifier = Modifier.fillMaxSize(), factory = {
            localWebView().apply {
                val bridge = FieldBridge(this, record, key)
                tag = bridge
                addJavascriptInterface(bridge, "WebeasyNative")
                loadUrl("$base/assets/website/field.html")
            }
        }, update = { view ->
            val bridge = view.tag as FieldBridge
            if (bridge.ready && bridge.value != record.optString(key)) bridge.pushValue(record.optString(key))
        }, onRelease = { it.removeJavascriptInterface("WebeasyNative"); it.destroy() })
    }

    private inner class FieldBridge(val view: WebView, val record: JSONObject, val key: String) {
        var ready = false
        var value = ""
        fun pushValue(content: String) {
            value = content
            val options = JSONObject().put("paragraphsOnly", key == "shortContent").put("simple", !advancedUI).put("language", resources.configuration.locales[0].toLanguageTag())
            view.evaluateJavascript("window.WebeasyField.setValue(${JSONObject.quote(content)}, $options);", null)
        }
        @JavascriptInterface fun request(serialized: String) {
            val message = runCatching { JSONObject(serialized) }.getOrNull() ?: return
            runOnUiThread {
                val id = message.optString("id")
                val payload = message.optJSONObject("payload") ?: JSONObject()
                when (message.optString("method")) {
                    "ready" -> { ready = true; pushValue(record.optString(key)); respond(view, id, JSONObject().put("mediaDetails", true).put("linkDetails", true)) }
                    "change" -> { value = payload.getString("content"); record.put(key, value); changed(); respond(view, id) }
                    "resize" -> respond(view, id)
                    "pageLinks" -> respond(view, id, JSONObject().put("pages", project?.getJSONArray("pages") ?: JSONArray())
                        .put("homePageId", project?.opt("homePageId") ?: JSONObject.NULL))
                    "linkDetails" -> {
                        if (pendingLinkDetails != null || pendingMediaDetails != null) respond(view, id, error = "Cannot open link details.")
                        else pendingLinkDetails = PendingLinkDetails(id, view, payload)
                    }
                    "mediaDetails" -> {
                        val kind = payload.optString("kind")
                        if (key == "shortContent" || pendingMediaDetails != null || kind !in listOf("image", "video"))
                            respond(view, id, error = "Cannot open media details.")
                        else pendingMediaDetails = PendingMediaDetails(id, kind, view)
                    }
                    "pickMedia" -> {
                        val kind = payload.optString("kind")
                        if (key == "shortContent" || pendingMedia != null || kind !in listOf("image", "video")) respond(view, id, error = "Cannot open media picker.")
                        else {
                            pendingMedia = PendingMedia(id, kind, view, payload.optString("basename"),
                                if (payload.has("width")) payload.optInt("width") else null,
                                if (payload.has("quality")) payload.optInt("quality") else null)
                            mediaPicker.launch(PickVisualMediaRequest(if (kind == "image") ActivityResultContracts.PickVisualMedia.ImageOnly else ActivityResultContracts.PickVisualMedia.VideoOnly))
                        }
                    }
                    else -> respond(view, id, error = "Unknown content-field operation.")
                }
            }
        }
    }

    @OptIn(ExperimentalMaterial3Api::class)
    @Composable
    private fun MediaDetails(pending: PendingMediaDetails) {
        var basename by remember { mutableStateOf("") }
        var alt by remember { mutableStateOf("") }
        var caption by remember { mutableStateOf("") }
        var width by remember { mutableStateOf(if (!advancedUI && pending.kind == "image" && pending.coverRecord == null) "400" else "") }
        var quality by remember { mutableStateOf(if (!advancedUI && pending.kind == "image" && pending.coverRecord == null) "85" else "") }
        var error by remember { mutableStateOf("") }
        fun finish(result: JSONObject? = null) {
            pendingMediaDetails = null
            pending.view?.let { respond(it, pending.id, result ?: JSONObject.NULL) }
            if (pending.coverRecord != null && result != null) {
                val options = result.getJSONObject("imageOptions")
                pendingMedia = PendingMedia("cover", "image", null, result.getString("basename"),
                    if (options.has("width")) options.getInt("width") else null,
                    if (options.has("quality")) options.getInt("quality") else null, pending.coverRecord, result.getString("alt"))
                mediaPicker.launch(PickVisualMediaRequest(ActivityResultContracts.PickVisualMedia.ImageOnly))
            }
        }
        BackHandler { finish() }
        Surface(Modifier.fillMaxSize()) {
            Scaffold(topBar = {
                TopAppBar(title = { Text(ui(if (pending.coverRecord != null) "Cover image" else if (pending.kind == "image") "Image details" else "Video details"),
                    maxLines = 1, overflow = TextOverflow.Ellipsis) },
                    navigationIcon = { OutlinedButton(onClick = { finish() }, contentPadding = PaddingValues(horizontal = 12.dp)) { Text(ui("Cancel")) } },
                    actions = { Button(contentPadding = PaddingValues(horizontal = 12.dp), onClick = {
                        val name = basename.trim()
                        if (name.isNotEmpty() && !name.matches(Regex("[A-Za-z0-9][A-Za-z0-9_-]{0,79}"))) {
                            error = "Use up to 80 letters, numbers, hyphens, or underscores for the basename, without an extension."
                        } else {
                            val options = JSONObject()
                            val values = listOf(Triple("width", width, 16384), Triple("quality", quality, 100))
                            if (pending.kind == "image" && values.any { (_, value, limit) ->
                                value.isNotBlank() && (value.trim().toIntOrNull()?.let { it in 1..limit } != true)
                            }) error = "Image width must be 1-16384 pixels and JPEG quality 1-100%."
                            else if (pending.coverRecord != null && width.isNotBlank() && width.trim().toInt() < 1200)
                                error = "Cover width must be at least 1200 pixels."
                            else {
                                if (pending.kind == "image") values.forEach { (key, value, _) ->
                                    if (value.isNotBlank()) options.put(key, value.trim().toInt())
                                }
                                finish(JSONObject().put("basename", name).put("alt", alt).put("caption", caption).put("imageOptions", options))
                            }
                        }
                    }) { Text(ui("Choose file")) } })
            }) { padding ->
                Column(Modifier.fillMaxSize().padding(padding).imePadding().verticalScroll(rememberScrollState()).padding(16.dp),
                    verticalArrangement = Arrangement.spacedBy(16.dp)) {
                    OutlinedTextField(basename, { basename = it }, Modifier.fillMaxWidth(), label = { Text(ui("File basename (optional)")) }, singleLine = true)
                    Text(ui("Leave blank for an automatic name. Use letters, numbers, hyphens, or underscores, without an extension. Duplicate names get a number."))
                    if (pending.kind == "image") {
                        OutlinedTextField(alt, { alt = it }, Modifier.fillMaxWidth(), label = { Text(ui("Alternative text")) })
                    }
                    if (pending.coverRecord == null) OutlinedTextField(caption, { caption = it }, Modifier.fillMaxWidth(), label = { Text(ui("Caption (optional)")) })
                    if (pending.kind == "image") {
                        Text(ui("Image optimization (optional)"), style = MaterialTheme.typography.titleMedium)
                        ImagePreset("Common image widths", width, listOf("320", "400", "640", "960", "1280", "1600", "1920", "2560")
                            .filter { pending.coverRecord == null || it.toInt() >= 1200 }, " px") { width = it }
                        OutlinedTextField(width, { width = it }, Modifier.fillMaxWidth(), label = { Text(ui("Maximum width (pixels, optional)")) },
                            singleLine = true, keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Number))
                        ImagePreset("Common JPEG qualities", quality, listOf("60", "70", "75", "80", "85", "90", "95", "100"), "%") { quality = it }
                        OutlinedTextField(quality, { quality = it }, Modifier.fillMaxWidth(), label = { Text(ui("JPEG quality (%, optional)")) },
                            singleLine = true, keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Number))
                        Text(ui("Leave both blank for normal import. Width preserves proportions and never enlarges images. Resized JPEG uses 85% quality unless specified. PNG remains lossless and keeps transparency. Animated images must be imported unchanged."))
                    } else Text(ui("MP4 is recommended for videos."))
                    if (error.isNotEmpty()) Text(ui(error), color = MaterialTheme.colorScheme.error)
                }
            }
        }
    }

    @OptIn(ExperimentalMaterial3Api::class)
    @Composable
    private fun ImagePreset(label: String, value: String, choices: List<String>, unit: String, onChange: (String) -> Unit) {
        var expanded by remember { mutableStateOf(false) }
        ExposedDropdownMenuBox(expanded = expanded, onExpandedChange = { expanded = it }) {
            OutlinedTextField(value = if (value.isEmpty()) ui("None") else value + unit,
                onValueChange = {}, readOnly = true, label = { Text(ui(label)) },
                trailingIcon = { ExposedDropdownMenuDefaults.TrailingIcon(expanded) },
                modifier = Modifier.menuAnchor(MenuAnchorType.PrimaryNotEditable).fillMaxWidth())
            ExposedDropdownMenu(expanded = expanded, onDismissRequest = { expanded = false }) {
                DropdownMenuItem(text = { Text(ui("None")) }, onClick = { onChange(""); expanded = false })
                choices.forEach { choice ->
                    DropdownMenuItem(text = { Text(choice + unit) }, onClick = { onChange(choice); expanded = false })
                }
            }
        }
    }

    @Composable
    private fun Preview(screen: Screen) {
        AndroidView(modifier = Modifier.fillMaxSize(), factory = {
            localWebView().apply {
                webViewClient = client(loader(screen.directory), preview = screen.directory != null)
                loadUrl(screen.url!!)
            }
        }, onRelease = { it.destroy() })
    }

    private fun local(uri: Uri) = uri.scheme == "https" && uri.host == "appassets.androidplatform.net"
    private fun denied() = WebResourceResponse("text/plain", "utf-8", 404, "Not found", emptyMap(), ByteArrayInputStream(byteArrayOf()))
    private fun loader(preview: File? = null): WebViewAssetLoader {
        val builder = WebViewAssetLoader.Builder().addPathHandler("/assets/", WebViewAssetLoader.AssetsPathHandler(this))
            .addPathHandler("/media/") { path -> runCatching {
                WebResourceResponse(URLConnection.guessContentTypeFromName(path) ?: "application/octet-stream", null,
                    store.cachedMedia(path).inputStream())
            }.getOrElse { denied() } }
        if (preview != null) builder.addPathHandler("/preview/", WebViewAssetLoader.InternalStoragePathHandler(this, preview))
        return builder.build()
    }
    private fun client(loader: WebViewAssetLoader, preview: Boolean = false, onFinished: () -> Unit = {}) = object : WebViewClient() {
        override fun shouldInterceptRequest(view: WebView, request: WebResourceRequest): WebResourceResponse {
            if (!local(request.url)) return denied()
            var url = request.url
            if (preview && url.path?.startsWith("/preview/") != true) {
                url = url.buildUpon().path("/preview" + url.path).build()
            }
            if (url.path?.endsWith("/") == true) url = url.buildUpon().path(url.path + "index.html").build()
            if (url.path?.startsWith("/assets/website/media/") == true) url = url.buildUpon().path(url.path!!.removePrefix("/assets/website")).build()
            return loader.shouldInterceptRequest(url) ?: denied()
        }
        override fun shouldOverrideUrlLoading(view: WebView, request: WebResourceRequest): Boolean {
            if (local(request.url)) return false
            if (preview && request.hasGesture() && request.url.scheme in listOf("https", "http", "mailto", "tel")) {
                runCatching { startActivity(Intent(Intent.ACTION_VIEW, request.url)) }
            }
            return true
        }
        override fun onPageFinished(view: WebView, url: String) { onFinished() }
    }
    @SuppressLint("SetJavaScriptEnabled")
    private fun localWebView() = WebView(this).apply {
        settings.javaScriptEnabled = true; settings.allowFileAccess = false; settings.allowContentAccess = false
        webChromeClient = WebChromeClient(); webViewClient = client(loader())
    }
    private fun respond(view: WebView, id: String, result: Any = JSONObject.NULL, error: String? = null) {
        val message = JSONObject().put("id", id).put("result", result)
        if (error != null) message.put("error", error)
        runOnUiThread { view.evaluateJavascript("window.WebeasyBridge.receive($message);", null) }
    }
    override fun onDestroy() {
        generator.destroy()
        worker.execute { sessionStore?.close() }; worker.shutdown()
        super.onDestroy()
    }
    companion object { private const val base = "https://appassets.androidplatform.net" }
}
