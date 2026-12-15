<?php
declare(strict_types=1);

function publicMime(string $path): ?string {
    if (preg_match('/\.(?:php[0-9]*|phtml|phar|cgi|fcgi|pl|py|asp[x]?|shtml)(?:\.|\/|$)/i', $path)) return null;
    $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    return match ($extension) {
        'css' => 'text/css', 'js', 'mjs' => 'text/javascript',
        'json', 'map' => 'application/json', 'webmanifest' => 'application/manifest+json',
        'xml' => 'application/xml', 'wasm' => 'application/wasm', 'svg' => 'image/svg+xml',
        'png', 'gif', 'webp', 'avif' => "image/$extension",
        'jpg', 'jpeg' => 'image/jpeg', 'ico' => 'image/x-icon',
        'woff', 'woff2', 'ttf', 'otf' => "font/$extension",
        'mp3' => 'audio/mpeg', 'mp4', 'webm', 'ogg' => "video/$extension", 'mov' => 'video/quicktime',
        'pdf' => 'application/pdf', 'txt' => 'text/plain',
        default => null,
    };
}

function validatePublicSite(Store $store, mixed $project, ?object $templates = null, ?object $assets = null): object {
    $catalog = catalog($store, $templates);
    $expected = [];
    foreach (['templates', 'components'] as $group) {
        foreach ($catalog->$group as $entry) $expected["webeasy_templates/$group/{$entry->id}.html"] = true;
    }
    foreach ($templates ?? [] as $path => $source) {
        if (!isset($expected[$path]) || trim($source) === '') throw new ApiError(422, 'Unknown or empty template.');
    }
    foreach (checkedAssets($assets ?? assetFiles($store)) as $path => $_) {
        if (publicMime($path) === null) throw new ApiError(422, 'A website asset has an unsupported publication filename.');
    }
    $rendered = renderProject('prepare', compact('project', 'catalog'));
    $request = $rendered->renderRequest;
    $validator = new TemplateRenderer($request->partials, $request->rawSlots);
    $paths = [];
    foreach ($request->documents as $document) {
        $path = $document->path;
        if (($path !== 'index.html' && !str_ends_with($path, '/index.html')) || preg_match('~\A(?:api|assets|media)/~', $path)
            || isset($paths[$path])) throw new ApiError(422, 'Invalid or conflicting publication route.');
        $paths[$path] = true;
        $validator->document($document, validateOnly: true);
    }
    foreach ($rendered->referencedMedia as $path) {
        if (!preg_match('~\Amedia/([A-Za-z0-9][A-Za-z0-9_-]{0,120}\.(?:jpe?g|png|webp|gif|mp4|webm|mov|ogg))\z~i', $path, $match)
            || publicMedia($store, $match[1]) === null) throw new ApiError(422, 'A referenced media file is missing or invalid.');
    }
    $store->setMetadata('public_version', jsonEncode([bin2hex(random_bytes(16)), $rendered->referencedMedia]));
    return $rendered->project;
}

function publicMedia(Store $store, string $filename): ?string {
    $media = $store->query('SELECT m.size, d.body FROM media m JOIN media_data d ON m.id = d.id WHERE m.filename = ?',
        [$filename])->fetch();
    $bytes = $media ? base64_decode($media['body'], true) : false;
    return $bytes !== false && strlen($bytes) === (int)$media['size'] ? $bytes : null;
}

function saveAndPublish(Store $store, int $revision, object $draft): object {
    return $store->write($revision, function () use ($store, $draft) {
        if (session($store)['role'] === 'viewer') throw new ApiError(403, 'This account can only view the shared site.');
        $draft->media = $store->media();
        $project = validatePublicSite($store, $draft);
        $previous = $store->project();
        $store->saveProject($project);
        $project->contentTimes = $store->recordContentTimes($previous);
        return $project;
    });
}
