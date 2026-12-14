<?php
declare(strict_types=1);

require_once __DIR__ . '/Store.php';

function renderProject(string $mode, mixed $input): object {
    $binary = getenv('WEBEASY_RENDERER') ?: dirname(__DIR__) . '/dist/renderer/webeasy';
    $descriptors = [tmpfile(), tmpfile()];
    if (!$descriptors[0] || !$descriptors[1]) throw new RuntimeException('Cannot open renderer streams.');
    try {
        fwrite($descriptors[0], jsonEncode($input));
        rewind($descriptors[0]);
        $process = proc_open([$binary, $mode], [0 => $descriptors[0], 1 => $descriptors[1], 2 => ['file', '/dev/null', 'a']], $pipes);
        if (!is_resource($process) || proc_close($process) !== 0) throw new RuntimeException('The renderer failed.');
        rewind($descriptors[1]);
        $output = jsonDecode(stream_get_contents($descriptors[1]));
        if (isset($output->error)) throw new ApiError(422, $output->error);
        return $output;
    } finally {
        foreach ($descriptors as $stream) fclose($stream);
    }
}

function templateSources(Store $store): object {
    if ($stored = $store->metadata('templates')) return jsonDecode($stored);
    $result = new stdClass();
    if ($index = $store->metadata('template_source_index')) {
        foreach (jsonDecode($index) as $path) $result->{$path} = $store->metadata("template_source/$path");
    }
    return $result;
}

function assetFiles(Store $store): object {
    if ($stored = $store->metadata('assets')) return jsonDecode($stored);
    $result = new stdClass();
    if ($index = $store->metadata('asset_overrides')) {
        foreach (jsonDecode($index) as $path => $entry) {
            $bytes = '';
            for ($n = 0; $n < $entry->chunks; $n++) $bytes .= base64_decode($store->metadata("asset_chunk/$path/$n"), true);
            $result->{$path} = base64_encode($bytes);
        }
    }
    return $result;
}

function catalog(Store $store, ?object $overrides = null): object {
    $root = getenv('WEBEASY_WEBSITE') ?: dirname(__DIR__) . '/apps/ios/Resources/Website';
    $catalog = jsonDecode(file_get_contents("$root/catalog.json"));
    $overrides ??= templateSources($store);
    foreach (['templates', 'components'] as $group) {
        foreach ($catalog->{$group} as $entry) {
            $path = "webeasy_templates/$group/{$entry->id}.html";
            if (isset($overrides->{$path})) $entry->source = $overrides->{$path};
        }
    }
    return $catalog;
}

function checkedTemplates(mixed $templates): object {
    if (!is_object($templates) || count((array)$templates) > 1024) throw new ApiError(422, 'Invalid templates.');
    foreach ($templates as $path => $value) {
        if (!preg_match('~\Awebeasy_templates/(templates|components)/[a-z][a-z0-9-]*\.html\z~D', $path)
            || !is_string($value) || strlen($value) > 262144) throw new ApiError(422, 'Invalid template.');
    }
    return $templates;
}

function checkedAssets(mixed $assets): object {
    if (!is_object($assets) || count((array)$assets) > 1024) throw new ApiError(422, 'Invalid assets.');
    $total = 0;
    foreach ($assets as $path => $value) {
        if (!preg_match('~\Aassets/(?:[A-Za-z0-9][A-Za-z0-9._-]*/)*[A-Za-z0-9][A-Za-z0-9._-]*\z~D', $path)
            || !is_string($value) || ($bytes = base64_decode($value, true)) === false
            || strlen($bytes) > 16 * 1024 * 1024 || ($total += strlen($bytes)) > 64 * 1024 * 1024) {
            throw new ApiError(422, 'Invalid website asset.');
        }
    }
    return $assets;
}

function session(Store $store): array {
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (!preg_match('/\ABearer ([a-f0-9]{64})\z/', $header, $token)) throw new ApiError(401, 'Sign in to Webeasy.');
    $session = $store->query('SELECT a.username, a.role FROM sessions s JOIN accounts a ON a.username = s.username
        WHERE s.token_hash = ? AND s.expires_at > ?', [hash('sha256', $token[1]), time()])->fetch();
    if (!$session) throw new ApiError(401, 'Sign in to Webeasy again.');
    return $session;
}

function legacyAccountId(string $username): string {
    return hash('sha256', "webeasy-legacy-account:$username");
}

function addAccount(Store $store, array $account, string $id): void {
    $store->insert('accounts', $account);
    $store->insert('account_ids', ['username' => $account['username'], 'account_id' => $id]);
}

function changeAccount(Store $store, ?string $target = null, ?string $role = null): void {
    $store->db->beginTransaction();
    try {
        // Serialize with account restore without changing the content revision.
        $store->db->exec('UPDATE site_revision SET revision = revision WHERE id = 1');
        $actor = session($store);
        $username = $actor['username'];
        if ($target !== null) {
            if ($actor['role'] !== 'admin') throw new ApiError(403, 'Only admins can manage users.');
            $account = $store->query('SELECT username, role FROM accounts WHERE username = ?', [$target])->fetch();
            if (!$account) throw new ApiError(404, 'User not found.');
            $username = $account['username'];
            if ($username === $actor['username']) throw new ApiError(409, 'You cannot manage your own account here.');
        }
        if ($role === null) {
            $id = $store->query('SELECT account_id FROM account_ids WHERE username = ?', [$username])->fetchColumn()
                ?: legacyAccountId($username);
            $store->insert('deleted_accounts', ['account_id' => $id]);
            $store->query('DELETE FROM invitations WHERE username = ?', [$username]);
            $store->query('DELETE FROM accounts WHERE username = ?', [$username]);
        } elseif ($role !== $account['role']) {
            $store->query('UPDATE accounts SET role = ? WHERE username = ?', [$role, $username]);
            $store->query('DELETE FROM sessions WHERE username = ?', [$username]);
        }
        $store->db->commit();
    } catch (Throwable $error) {
        $store->db->rollBack();
        throw $error;
    }
}

function backup(Store $store, bool $inApp = true): array {
    if ($inApp && (int)$store->query('SELECT SUM(size) FROM media')->fetchColumn() > 64 * 1024 * 1024) {
        throw new ApiError(413, 'The backup is too large for an in-app transfer. Use the backup CLI.');
    }
    return ['version' => 1, 'project' => $store->project() + ['contentTimes' => $store->contentTimes()],
        'templates' => templateSources($store), 'assets' => assetFiles($store),
        'published' => ($published = $store->metadata('published_project')) ? jsonDecode($published) : null,
        'media' => (object)$store->query('SELECT id, body FROM media_data')->fetchAll(PDO::FETCH_KEY_PAIR)];
}

function restore(Store $store, object $input): void {
    if (($input->version ?? null) !== 1 || !is_object($input->project ?? null) || !is_array($input->project->media ?? null)
        || !is_object($input->media ?? null)) throw new ApiError(422, 'Invalid shared-site backup.');
    $templates = checkedTemplates($input->templates ?? null);
    $assets = checkedAssets($input->assets ?? null);
    $project = renderProject('normalize', $input->project)->project;
    $published = isset($input->published) ? renderProject('normalize', $input->published)->project : null;
    foreach (['asides', 'sections', 'pages', 'news', 'media_data', 'media'] as $table) $store->db->exec("DELETE FROM $table");
    foreach ($project->media as $record) {
        $body = $input->media->{$record->id} ?? null;
        if (!is_string($body) || ($bytes = base64_decode($body, true)) === false || strlen($bytes) !== $record->size
            || $record->size > 32 * 1024 * 1024) throw new ApiError(422, 'The backup has invalid media.');
        $store->insertMedia((array)$record);
        $store->insert('media_data', ['id' => $record->id, 'body' => base64_encode($bytes)]);
    }
    $store->saveProject($project);
    $store->restoreContentTimes($input->project->contentTimes ?? new stdClass());
    $store->setMetadata('templates', jsonEncode($templates));
    $store->setMetadata('assets', jsonEncode($assets));
    $store->setMetadata('published_project', $published ? jsonEncode($published) : '');
}

function seed(Store $store): void {
    $store->db->beginTransaction();
    try {
        if ($store->query('SELECT revision FROM site_revision WHERE id = 1')->fetchColumn() !== false) {
            $store->db->commit();
            return;
        }
        $root = dirname(__DIR__) . '/shared/starter-site';
        $starter = jsonDecode(file_get_contents("$root/content.json"));
        foreach ($starter->media as $item) {
            $media = (array)$item;
            $store->insertMedia($media);
            $store->insert('media_data', ['id' => $media['id'], 'body' => base64_encode(file_get_contents("$root/media/{$item->filename}"))]);
        }
        $store->saveProject($starter);
        foreach (jsonDecode(file_get_contents("$root/metadata.json")) as $name => $value) $store->setMetadata($name, $value);
        $store->insert('site_revision', ['id' => 1, 'revision' => 1]);
        $store->db->commit();
    } catch (Throwable $error) {
        $store->db->rollBack();
        throw $error;
    }
}
