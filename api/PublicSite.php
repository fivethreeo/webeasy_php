<?php
declare(strict_types=1);

require_once __DIR__ . '/Application.php';

function publicPage(Store $store, string $path, ?string $version, ?Closure &$cacheWrite): ?string {
    $file = hash('sha256', $path);
    $directory = "$store->root/render-cache";
    // Use a fixed number of slots so deleted and renamed URLs cannot grow the cache indefinitely.
    $slot = "$directory/" . substr($file, 0, 2) . '.json';
    $rendererVersion = hash('sha256', hash_file('sha256', __DIR__ . '/TemplateRenderer.php')
        . hash_file('sha256', __DIR__ . '/ProjectRenderer.php') . hash_file('sha256', __DIR__ . '/RichText.php')
        . hash_file('sha256', (getenv('WEBEASY_WEBSITE') ?: dirname(__DIR__) . '/apps/ios/Resources/Website') . '/catalog.json'));
    $cached = null;
    if (is_file($slot)) {
        try {
            $candidate = jsonDecode(file_get_contents($slot));
            if (($candidate->path ?? null) === $path && $candidate->renderer === $rendererVersion) $cached = $candidate;
        } catch (Throwable) {
            // Cache files are disposable.
        }
    }
    if ($cached && $version !== null && $cached->version === $version) return $cached->html;

    $request = renderProject('document', ['project' => $store->project(), 'catalog' => catalog($store), 'path' => $path]);
    $document = $request->documents[0] ?? null;
    if (!$document) return null;
    $key = hash('sha256', jsonEncode([$request->rawSlots, $document]));
    $matches = ($cached->key ?? null) === $key;
    if ($matches) {
        foreach ($cached->dependencies as $id => $digest) {
            if (!isset($request->partials->$id) || hash('sha256', $request->partials->$id) !== $digest) {
                $matches = false;
                break;
            }
        }
    }
    if ($matches) {
        $entry = $cached;
    } else {
        $renderer = new TemplateRenderer($request->partials, $request->rawSlots);
        $html = $renderer->document($document);
        $entry = (object)['path' => $path, 'renderer' => $rendererVersion, 'key' => $key,
            'dependencies' => $renderer->dependencies(), 'html' => $html];
    }
    $entry->version = $version;
    if ($matches && $version === null) return $entry->html;
    $cacheWrite = static function () use ($directory, $entry, $slot): void {
        if (!is_dir($directory) && !@mkdir($directory, 0700) && !is_dir($directory)) return;
        $tmp = @tempnam($directory, '.page-');
        if ($tmp !== false) {
            try {
                $bytes = jsonEncode($entry);
                if (@file_put_contents($tmp, $bytes) === strlen($bytes)) @rename($tmp, $slot);
            } finally {
                if (is_file($tmp)) @unlink($tmp);
            };
        }
    };
    return $entry->html;
}

function publicResource(Store $store, string $path, ?array $state, ?Closure &$cacheWrite): ?array {
    if (str_starts_with($path, '/assets/')) {
        $name = substr($path, 1);
        $type = publicMime($name);
        if ($type === null) return null;
        $custom = assetFiles($store)->$name ?? null;
        if ($custom !== null) {
            $bytes = base64_decode($custom, true);
        } elseif (in_array($name, ['assets/site.css', 'assets/site.js', 'assets/logo.svg', 'assets/coast.svg'], true)) {
            $website = getenv('WEBEASY_WEBSITE') ?: dirname(__DIR__) . '/apps/ios/Resources/Website';
            $bytes = file_get_contents("$website/$name");
        } else {
            return null;
        }
        return $bytes === false ? null : [$type, $bytes];
    }
    if (preg_match('~\A/media/([A-Za-z0-9][A-Za-z0-9_-]{0,120}\.(?:jpe?g|png|webp|gif|mp4|webm|mov|ogg))\z~i', $path, $match)) {
        $references = $state[1] ?? renderProject('references', ['project' => $store->project()])->referencedMedia;
        if (!in_array(substr($path, 1), $references, true)) return null;
        $bytes = publicMedia($store, $match[1]);
        return $bytes === null ? null : [publicMime($path), $bytes];
    }
    $document = str_ends_with($path, '/index.html') ? substr($path, 1) : trim($path, '/') . '/index.html';
    $html = publicPage($store, ltrim($document, '/'), $state[0] ?? null, $cacheWrite);
    return $html === null ? null : ['text/html; charset=utf-8', $html];
}

function servePublicSite(string $path, string $method): void {
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    if (!in_array($method, ['GET', 'HEAD'], true)) {
        header('Allow: GET, HEAD');
        http_response_code(405);
        return;
    }
    if (!preg_match('~\A/(?:[A-Za-z0-9][A-Za-z0-9_.-]*/)*(?:[A-Za-z0-9][A-Za-z0-9_.-]*)?\z~', $path)) {
        http_response_code(404);
        return;
    }
    try {
        $store = new Store();
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $cacheWrite = null;
            $revision = $store->revision();
            $state = $store->metadata('public_version');
            $state = $state === null ? null : jsonDecode($state);
            $result = publicResource($store, $path, $state, $cacheWrite);
            if ($revision === $store->revision()) break;
        }
        if ($attempt === 3) {
            http_response_code(503);
            return;
        }
        if ($cacheWrite !== null) $cacheWrite();
    } catch (Throwable $error) {
        error_log('Webeasy public site error: ' . get_class($error) . ' (' . $error->getCode() . ')');
        http_response_code(500);
        return;
    }
    if ($result === null) {
        http_response_code(404);
        return;
    }
    [$type, $bytes] = $result;
    $isPage = $type === 'text/html; charset=utf-8';
    if ($isPage && !str_ends_with($path, '/') && !str_ends_with($path, '/index.html')) {
        $query = $_SERVER['QUERY_STRING'] ?? '';
        header('Location: ' . $path . '/' . ($query !== '' ? '?' . $query : ''), true, 308);
        return;
    }
    header("Content-Type: $type");
    $size = strlen($bytes);
    if (!$isPage) {
        header('Accept-Ranges: bytes');
        if ($method === 'GET' && preg_match('/\Abytes=(\d*)-(\d*)\z/', $_SERVER['HTTP_RANGE'] ?? '', $range)
            && ($range[1] !== '' || $range[2] !== '')) {
            $start = $range[1] === '' ? max(0, $size - (int)$range[2]) : (int)$range[1];
            $end = $range[1] === '' || $range[2] === '' ? $size - 1 : min($size - 1, (int)$range[2]);
            if ($start > $end) {
                header("Content-Range: bytes */$size", true, 416);
                return;
            }
            header("Content-Range: bytes $start-$end/$size", true, 206);
            $bytes = substr($bytes, $start, $end - $start + 1);
        }
    }
    header('Content-Length: ' . strlen($bytes));
    if ($method === 'GET') echo $bytes;
}
