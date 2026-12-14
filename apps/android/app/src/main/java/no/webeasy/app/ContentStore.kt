package no.webeasy.app

import android.content.Context
import android.graphics.Bitmap
import android.graphics.BitmapFactory
import android.graphics.ImageDecoder
import android.graphics.Matrix
import android.graphics.drawable.AnimatedImageDrawable
import android.graphics.drawable.BitmapDrawable
import android.media.ExifInterface
import android.os.Build
import org.json.JSONArray
import org.json.JSONObject
import java.io.File
import java.io.InputStream
import java.util.Base64
import java.util.UUID
import java.util.zip.ZipEntry
import java.util.zip.ZipOutputStream
import kotlin.math.roundToInt

class ContentStore(private val context: Context, val api: SharedApi) : AutoCloseable {
    val mediaDirectory = File(context.cacheDir, "media-${UUID.randomUUID()}").apply { check(mkdirs()) }

    override fun close() { mediaDirectory.deleteRecursively() }
    internal fun <T> restoreOperation(operation: () -> T): T = operation()
    private fun JSONArray.objects() = List(length()) { getJSONObject(it) }

    fun project(): JSONObject = api.json("project").also { project ->
        val media = project.getJSONArray("media").objects().associateBy { it.getString("id") }
        fun covers(records: JSONArray) {
            for (node in records.objects()) {
                media[node.optString("coverMediaId")]?.let { runCatching { cachedMedia(it.getString("filename"), true) } }
                node.optJSONArray("children")?.let(::covers)
            }
        }
        covers(project.getJSONArray("pages")); covers(project.getJSONArray("news"))
    }
    @Synchronized
    fun cachedMedia(filename: String, refresh: Boolean = false): File = safeFile(mediaDirectory, filename).also {
        if (refresh || !it.isFile) it.writeBytes(api.media(filename))
    }
    fun save(project: JSONObject): JSONObject = api.json("project", "PUT", project, write = true)
    fun render(project: JSONObject): JSONObject =
        api.json("render", "POST", JSONObject().put("project", project).put("compile", true))
    fun publishedSnapshot(): String? = api.json("published").optJSONObject("project")?.toString()
    fun templateSources(): JSONObject? = api.json("templates").takeIf { it.length() > 0 }
    fun saveTemplateSources(sources: JSONObject) { api.json("templates", "PUT", sources, write = true) }
    fun assetFiles(): Map<String, ByteArray> = api.json("assets").let { assets ->
        assets.keys().asSequence().associateWith { Base64.getDecoder().decode(assets.getString(it)) }
    }

    fun customizationFiles(): Map<String, ByteArray> {
        val overrides = templateSources()
        val catalog = JSONObject(context.assets.open("website/catalog.json").bufferedReader().use { it.readText() })
        val files = mutableMapOf<String, ByteArray>()
        for (group in listOf("templates", "components")) {
            for (entry in catalog.getJSONArray(group).objects()) {
                val path = "webeasy_templates/$group/${entry.getString("id")}.html"
                files[path] = (if (overrides?.has(path) == true) overrides.getString(path) else entry.getString("source")).toByteArray()
            }
        }
        for (path in CustomizationAssets.bundled) files[path] = context.assets.open("website/$path").use { it.readBytes() }
        files.putAll(assetFiles())
        return files
    }

    fun saveCustomization(sources: JSONObject, assets: Map<String, ByteArray>) {
        CustomizationAssets.validate(assets)
        api.json("customization", "PUT", JSONObject().put("templates", sources)
            .put("assets", JSONObject(assets.mapValues { Base64.getEncoder().encodeToString(it.value) })), write = true)
    }

    fun backupSnapshot(): File {
        val snapshot = api.json("backup")
        val directory = File(context.cacheDir, "backup-${UUID.randomUUID()}").apply { check(mkdirs()) }
        try { File(directory, "webeasy-site.json").writeText(snapshot.toString()); return directory }
        catch (error: Exception) { directory.deleteRecursively(); throw error }
    }

    fun restoreSnapshot(directory: File) {
        api.json("backup", "PUT", JSONObject(File(directory, "webeasy-site.json").readText()), write = true)
        mediaDirectory.listFiles()?.forEach(File::delete)
    }

    private fun imageSize(originalWidth: Int, originalHeight: Int, width: Int?): Pair<Int, Int> {
        require(originalWidth > 0 && originalHeight > 0) { "Cannot read this image. Choose JPEG or PNG." }
        val targetWidth = minOf(width ?: originalWidth, originalWidth)
        val targetHeight = maxOf(1, (originalHeight.toDouble() * targetWidth / originalWidth).roundToInt())
        require(targetWidth.toLong() * targetHeight <= 32_000_000) {
            "Image is too large to optimize. Choose a smaller maximum width."
        }
        return targetWidth to targetHeight
    }

    private fun optimizedBitmap(source: File, mimeType: String, width: Int?): Bitmap {
        if (Build.VERSION.SDK_INT >= 28) {
            val drawable = ImageDecoder.decodeDrawable(ImageDecoder.createSource(source)) { decoder, info, _ ->
                val (targetWidth, targetHeight) = imageSize(info.size.width, info.size.height, width)
                decoder.allocator = ImageDecoder.ALLOCATOR_SOFTWARE
                decoder.setTargetSize(targetWidth, targetHeight)
            }
            require(drawable !is AnimatedImageDrawable) {
                "Animated images must be imported with width and quality left blank."
            }
            return (drawable as? BitmapDrawable)?.bitmap ?: error("Cannot resize this image. Choose JPEG or PNG.")
        }
        require(mimeType !in setOf("image/gif", "image/webp")) {
            "On this Android version, import GIF and WebP with width and quality left blank."
        }
        val orientation = runCatching {
            ExifInterface(source.path).getAttributeInt(ExifInterface.TAG_ORIENTATION, ExifInterface.ORIENTATION_NORMAL)
        }.getOrDefault(ExifInterface.ORIENTATION_NORMAL)
        val bounds = BitmapFactory.Options().apply { inJustDecodeBounds = true }
        BitmapFactory.decodeFile(source.path, bounds)
        val rotated = orientation in 5..8
        val (targetWidth, targetHeight) = imageSize(
            if (rotated) bounds.outHeight else bounds.outWidth,
            if (rotated) bounds.outWidth else bounds.outHeight, width)
        val options = BitmapFactory.Options().apply { inSampleSize = 1 }
        val originalWidth = if (rotated) bounds.outHeight else bounds.outWidth
        while (originalWidth / (options.inSampleSize * 2) >= targetWidth) options.inSampleSize *= 2
        val image = BitmapFactory.decodeFile(source.path, options) ?: error("Cannot decode this image. Choose JPEG or PNG.")
        val matrix = Matrix().apply {
            when (orientation) {
                ExifInterface.ORIENTATION_FLIP_HORIZONTAL -> setScale(-1f, 1f)
                ExifInterface.ORIENTATION_ROTATE_180 -> setRotate(180f)
                ExifInterface.ORIENTATION_FLIP_VERTICAL -> setScale(1f, -1f)
                ExifInterface.ORIENTATION_TRANSPOSE -> { setRotate(90f); postScale(-1f, 1f) }
                ExifInterface.ORIENTATION_ROTATE_90 -> setRotate(90f)
                ExifInterface.ORIENTATION_TRANSVERSE -> { setRotate(-90f); postScale(-1f, 1f) }
                ExifInterface.ORIENTATION_ROTATE_270 -> setRotate(-90f)
            }
        }
        var upright = image
        var result: Bitmap? = null
        try {
            upright = Bitmap.createBitmap(image, 0, 0, image.width, image.height, matrix, true)
            val resized = Bitmap.createScaledBitmap(upright, targetWidth, targetHeight, true)
            result = resized
            return resized
        } finally {
            if (image !== result) image.recycle()
            if (upright !== image && upright !== result) upright.recycle()
        }
    }

    fun importMedia(input: InputStream, mimeType: String, originalName: String, basename: String = "",
                    width: Int? = null, quality: Int? = null, minimumWidth: Int? = null): JSONObject {
        val id = UUID.randomUUID().toString()
        val requested = basename.trim()
        val stem = requested.ifEmpty { id }
        val temporary = File(mediaDirectory, "$id.incoming")
        var destination: File? = null
        fun nextFile(extension: String): File {
            var number = 1
            while (true) {
                val filename = "$stem${if (number == 1) "" else "-$number"}.$extension"
                val file = safeFile(mediaDirectory, filename)
                if (!file.exists()) return file
                number += 1
            }
        }
        try {
            input.use { source ->
                require((width == null || width in 1..16384) && (quality == null || quality in 1..100) &&
                    (mimeType.startsWith("image/") || (width == null && quality == null))) {
                    "Image width must be 1-16384 pixels and JPEG quality 1-100%."
                }
                require(requested.isEmpty() || requested.matches(Regex("[A-Za-z0-9][A-Za-z0-9_-]{0,79}"))) {
                    "Use up to 80 letters, numbers, hyphens, or underscores for the basename, without an extension."
                }
                temporary.outputStream().use(source::copyTo)
            }
            require(temporary.length() > 0) { "The selected media file is empty." }
            if (minimumWidth != null) {
                require(mimeType.startsWith("image/") && (width == null || width >= minimumWidth)) { "Cover width must be at least $minimumWidth pixels." }
                verifyMinimumWidth(temporary, minimumWidth)
            }
            var type = mimeType.lowercase()
            if (type.startsWith("image/") && (width != null || quality != null)) {
                val image = optimizedBitmap(temporary, type, width)
                try {
                    val png = type == "image/png" || image.hasAlpha()
                    type = if (png) "image/png" else "image/jpeg"
                    destination = nextFile(if (png) "png" else "jpg")
                    destination.outputStream().use {
                        require(image.compress(if (png) Bitmap.CompressFormat.PNG else Bitmap.CompressFormat.JPEG, quality ?: 85, it)) {
                            "Cannot save the resized image."
                        }
                    }
                } finally { image.recycle() }
            } else if (type in setOf("image/heic", "image/heif", "image/heic-sequence", "image/heif-sequence")) {
                val bounds = BitmapFactory.Options().apply { inJustDecodeBounds = true }
                BitmapFactory.decodeFile(temporary.path, bounds)
                val options = BitmapFactory.Options().apply { inSampleSize = 1 }
                while (maxOf(bounds.outWidth, bounds.outHeight) / options.inSampleSize > 2560) options.inSampleSize *= 2
                val image = BitmapFactory.decodeFile(temporary.path, options) ?: error("Cannot decode this image. Choose JPEG or PNG.")
                try {
                    destination = nextFile("jpg")
                    destination.outputStream().use { require(image.compress(Bitmap.CompressFormat.JPEG, 90, it)) }
                } finally { image.recycle() }
                type = "image/jpeg"
            } else {
                val extension = extensions[type] ?: error("Unsupported media format. Use JPEG, PNG, GIF, WebP, or MP4.")
                destination = nextFile(extension)
                check(temporary.renameTo(destination)) { "Cannot store the selected media." }
            }
            val file = requireNotNull(destination)
            if (minimumWidth != null) verifyMinimumWidth(file, minimumWidth)
            val media = JSONObject().put("id", id).put("filename", file.name).put("mimeType", type)
                .put("originalName", originalName).put("size", file.length())
            val saved = api.upload(file, media)
            val target = safeFile(mediaDirectory, saved.getString("filename"))
            if (file != target) { file.copyTo(target, overwrite = true); file.delete() }
            return saved
        } catch (error: Exception) {
            destination?.delete()
            throw error
        } finally { temporary.delete() }
    }

    private fun verifyMinimumWidth(file: File, minimum: Int) {
        val bounds = BitmapFactory.Options().apply { inJustDecodeBounds = true }
        BitmapFactory.decodeFile(file.path, bounds)
        val orientation = runCatching { ExifInterface(file.path).getAttributeInt(ExifInterface.TAG_ORIENTATION, 1) }.getOrDefault(1)
        val width = if (orientation in 5..8) bounds.outHeight else bounds.outWidth
        require(width >= minimum) { "Cover images must be at least $minimum pixels wide; smaller images are not enlarged." }
    }

    fun prepareSite(files: JSONArray, references: JSONArray): File {
        val token = UUID.randomUUID().toString()
        val directory = File(context.cacheDir, "website-$token").apply { mkdirs() }
        try {
            val assets = assetFiles()
            for (record in files.objects()) {
                val path = record.getString("path")
                require(path.endsWith(".html"))
                safeFile(directory, path).also { it.parentFile!!.mkdirs() }.writeText(record.getString("html"))
            }
            for (path in (listOf("assets/site.css", "assets/site.js", "assets/logo.svg") + List(references.length()) { references.getString(it) } + assets.keys).distinct()) {
                val target = safeFile(directory, path).also { it.parentFile!!.mkdirs() }
                if (path.startsWith("assets/")) {
                    val customized = assets[path]
                    if (customized != null) target.writeBytes(customized)
                    else context.assets.open("website/$path").use { source -> target.outputStream().use(source::copyTo) }
                }
                else {
                    require(path.startsWith("media/"))
                    val filename = path.removePrefix("media/")
                    target.writeBytes(api.media(filename))
                }
            }
            return directory
        } catch (error: Exception) {
            directory.deleteRecursively()
            throw error
        }
    }

    fun exportSite(files: JSONArray, references: JSONArray): File {
        val directory = prepareSite(files, references)
        val archive = File(context.cacheDir, "exports/webeasy-${UUID.randomUUID()}.zip").also { it.parentFile!!.mkdirs() }
        try {
            ZipOutputStream(archive.outputStream()).use { zip ->
                directory.walkTopDown().filter(File::isFile).forEach { file ->
                    zip.putNextEntry(ZipEntry(file.relativeTo(directory).invariantSeparatorsPath))
                    file.inputStream().use { it.copyTo(zip) }
                    zip.closeEntry()
                }
            }
            return archive
        } catch (error: Exception) {
            archive.delete()
            throw error
        } finally { directory.deleteRecursively() }
    }

    companion object {
        val extensions = mapOf("image/jpeg" to "jpg", "image/png" to "png", "image/gif" to "gif",
            "image/webp" to "webp", "video/mp4" to "mp4", "video/webm" to "webm",
            "video/quicktime" to "mov", "video/ogg" to "ogg")

        fun safeFile(root: File, path: String): File {
            require(path.matches(Regex("[a-zA-Z0-9][a-zA-Z0-9._/-]*")) && path.split("/").none { it == ".." || it == "." })
            return File(root, path).canonicalFile.also {
                require(it.path.startsWith(root.canonicalPath + File.separator)) { "Invalid file path." }
            }
        }
    }
}
