<?php
declare(strict_types=1);

function writePublishedFile(string $build, string $path, string $bytes): void {
    if (!preg_match('~\A(?:[a-zA-Z0-9][a-zA-Z0-9_.-]*/)*[a-zA-Z0-9][a-zA-Z0-9_.-]*\z~D', $path)) {
        throw new ApiError(422, 'Invalid publication file path.');
    }
    $file = "$build/$path";
    $directory = dirname($file);
    if ((!is_dir($directory) && !mkdir($directory, 0755, true)) || file_put_contents($file, $bytes) !== strlen($bytes)) {
        throw new RuntimeException('Cannot write static website.');
    }
}

function clearPublishedBuild(string $root, string $name): void {
    if (!preg_match('/\Abuild-[a-f0-9]{32}\z/', $name) || is_link("$root/$name") || !is_dir("$root/$name")) return;
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$name", FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) {
        if ($file->isDir() && !$file->isLink()) @rmdir($file->getPathname());
        else @unlink($file->getPathname());
    }
    @rmdir("$root/$name");
}

function buildPublicSite(Store $store, string $build, object $rendered): void {
    foreach ($rendered->files as $file) {
        if (!str_ends_with($file->path, '.html')) throw new RuntimeException('Invalid renderer output.');
        writePublishedFile($build, $file->path, $file->html);
    }
    if (!is_file("$build/index.html")) throw new ApiError(422, 'Set a home page before publishing.');

    $assets = (array)checkedAssets(assetFiles($store));
    $website = getenv('WEBEASY_WEBSITE') ?: dirname(__DIR__) . '/apps/ios/Resources/Website';
    foreach (['assets/site.css', 'assets/site.js', 'assets/logo.svg', 'assets/coast.svg'] as $path) {
        if (!isset($assets[$path])) {
            $bytes = file_get_contents("$website/$path");
            if ($bytes === false) throw new RuntimeException('A bundled website asset is missing.');
            writePublishedFile($build, $path, $bytes);
        }
    }
    foreach ($assets as $path => $data) {
        // Only publish static assets; reject executable and server configuration filenames.
        if (!preg_match('~\.(?:css|js|mjs|map|json|webmanifest|xml|wasm|svg|png|gif|jpe?g|webp|avif|ico|woff2?|ttf|otf|mp[34]|webm|pdf|txt)\z~iD', $path)
            || preg_match('/\.(?:php[0-9]*|phtml|phar|cgi|fcgi|pl|py|asp[x]?|shtml)(?:\.|\/|$)/i', $path)) {
            throw new ApiError(422, 'A website asset has an unsupported publication filename.');
        }
        writePublishedFile($build, $path, base64_decode($data, true));
    }
    foreach ($rendered->referencedMedia as $path) {
        if (!preg_match('~\Amedia/([a-zA-Z0-9][a-zA-Z0-9_-]{0,120}\.(?:jpe?g|png|webp|gif|mp4|webm))\z~iD', $path, $match)) {
            throw new ApiError(422, 'Invalid media reference in website.');
        }
        $media = $store->query('SELECT m.size, d.body FROM media m JOIN media_data d ON m.id = d.id WHERE m.filename = ?',
            [$match[1]])->fetch();
        $bytes = $media ? base64_decode($media['body'], true) : false;
        if ($bytes === false || strlen($bytes) !== (int)$media['size']) throw new ApiError(422, 'A referenced media file is missing.');
        writePublishedFile($build, $path, $bytes);
    }
}

function saveAndPublish(Store $store, int $revision, object $draft): object {
    $root = dirname(__DIR__) . '/site';
    if (!is_dir($root) && !@mkdir($root, 0755) && !is_dir($root)) throw new RuntimeException('Cannot create publication directory.');
    $lock = fopen("$root/.publish-lock", 'c');
    if (!$lock) throw new RuntimeException('Cannot open publication lock.');
    $build = 'build-' . bin2hex(random_bytes(16));
    $next = "$root/.next-$build";
    $current = "$root/current";
    $previous = false;
    $activated = false;
    try {
        if (!flock($lock, LOCK_EX)) throw new RuntimeException('Cannot lock publication directory.');
        if (is_link($current)) {
            $previous = readlink($current);
            if (!is_string($previous) || !preg_match('/\Abuild-[a-f0-9]{32}\z/', $previous)) {
                throw new RuntimeException('The public document root is not managed by Webeasy.');
            }
        } elseif (file_exists($current)) {
            throw new RuntimeException('The public document root is not managed by Webeasy.');
        }
        $project = $store->write($revision, function () use ($store, $draft, $root, $build, $next, $current, &$activated) {
            if (session($store)['role'] === 'viewer') throw new ApiError(403, 'This account can only view the shared site.');
            $draft->media = $store->media();
            $rendered = renderProject('compile', ['project' => $draft, 'catalog' => catalog($store)]);
            if (!mkdir("$root/$build", 0755)) throw new RuntimeException('Cannot stage publication.');
            buildPublicSite($store, "$root/$build", $rendered);
            $previousProject = $store->project();
            $store->saveProject($rendered->project);
            $rendered->project->contentTimes = $store->recordContentTimes($previousProject);
            $store->setMetadata('published_project', jsonEncode($rendered->project));
            if (!symlink($build, $next) || !rename($next, $current)) throw new RuntimeException('Cannot activate publication.');
            $activated = true;
            return $rendered->project;
        });
    } catch (Throwable $error) {
        if ($activated) {
            $restored = $previous === false ? unlink($current) : symlink($previous, $next) && rename($next, $current);
            if (!$restored) {
                error_log('Webeasy could not restore the previous public build.');
                throw $error;
            }
        }
        clearPublishedBuild($root, $build);
        throw $error;
    } finally {
        if (is_link($next)) @unlink($next);
        fclose($lock);
    }
    if ($previous !== false) clearPublishedBuild($root, $previous);
    return $project;
}
