<?php
declare(strict_types=1);

require dirname(__DIR__) . '/Application.php';

header('Cache-Control: no-store, no-transform');
header('X-Content-Type-Options: nosniff');

function respond(mixed $response, int $status = 200): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo jsonEncode($response);
    exit;
}

function contactPage(bool $asJson): never {
    $file = dirname(__DIR__) . '/contact.json';
    $settings = is_file($file) ? jsonDecode(file_get_contents($file)) : null;
    $email = $settings->{'support-email'} ?? '';
    $privacy = $settings->{'privacy-url'} ?? '';
    $email = is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '';
    $privacy = is_string($privacy) && filter_var($privacy, FILTER_VALIDATE_URL)
        && str_starts_with($privacy, 'https://') && parse_url($privacy, PHP_URL_USER) === null ? $privacy : '';
    if ($asJson) respond(['email' => $email, 'privacy' => $privacy]);
    header('Content-Type: text/html; charset=utf-8');
    header("Content-Security-Policy: default-src 'none'; base-uri 'none'; frame-ancestors 'none'");
    echo '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>Support and privacy</title><main><h1>Support and privacy</h1>';
    if ($email) {
        $address = htmlspecialchars($email, ENT_QUOTES, 'UTF-8');
        $recipient = str_replace('%40', '@', rawurlencode($email));
        echo "<p>Support: <a href=\"mailto:$recipient\">$address</a></p>";
    }
    if ($privacy) {
        $url = htmlspecialchars($privacy, ENT_QUOTES, 'UTF-8');
        echo "<p><a href=\"$url\">Privacy policy</a></p>";
    }
    if (!$email && !$privacy) echo '<p>The site operator has not provided contact details.</p>';
    echo '</main></html>';
    exit;
}

function body(int $limit = 16 * 1024 * 1024): string {
    if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > $limit) throw new ApiError(413, 'Request is too large.');
    $input = file_get_contents('php://input', false, null, 0, $limit + 1);
    if ($input === false || strlen($input) > $limit) throw new ApiError(413, 'Request is too large.');
    return $input;
}

function payload(int $limit = 16 * 1024 * 1024): object {
    try {
        $data = jsonDecode(body($limit));
    } catch (JsonException) {
        throw new ApiError(400, 'Invalid JSON.');
    }
    if (!is_object($data)) throw new ApiError(400, 'A JSON object is required.');
    return $data;
}

function expectedRevision(): int {
    // Hosting proxies may weaken the numeric revision ETag when compressing the response.
    if (!preg_match('/\A(?:W\/)?"([1-9][0-9]{0,9})"\z/', $_SERVER['HTTP_IF_MATCH'] ?? '', $match)) {
        throw new ApiError(428, 'Load the shared site before editing it.');
    }
    return (int)$match[1];
}

function putTag(int $revision): void {
    header('ETag: "' . $revision . '"');
}

function createSession(Store $store, string $username, string $role): array {
    $token = bin2hex(random_bytes(32));
    $store->insert('sessions', ['token_hash' => hash('sha256', $token), 'username' => $username,
        'expires_at' => time() + 30 * 86400]);
    return ['token' => $token, 'role' => $role, 'username' => $username];
}

function signInAccount(Store $store, string $username): array|false {
    return $store->query('SELECT a.username, a.role, a.password_hash, i.account_id
        FROM accounts a LEFT JOIN account_ids i ON i.username = a.username WHERE a.username = ?', [$username])->fetch();
}

try {
    $route = trim(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/');
    $prefix = trim(getenv('WEBEASY_API_PREFIX') ?: '', '/');
    if ($prefix && str_starts_with($route, $prefix . '/')) $route = substr($route, strlen($prefix) + 1);
    $method = $_SERVER['REQUEST_METHOD'];
    if ($route === 'session' || $route === 'render') {
        $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
        $editor = getenv('WEBEASY_EDITOR_ORIGIN');
        header('Vary: Origin');
        if ($editor && $origin === $editor && preg_match('~\Ahttps://[a-zA-Z0-9.-]+(?::[0-9]+)?\z~', $editor)) {
            header("Access-Control-Allow-Origin: $editor");
            if ($method === 'OPTIONS') {
                header('Access-Control-Allow-Methods: ' . ($route === 'session' ? 'POST, DELETE' : 'POST'));
                header('Access-Control-Allow-Headers: Authorization, Content-Type');
                http_response_code(204);
                exit;
            }
        } elseif ($method === 'OPTIONS') {
            respond(['error' => 'Browser editor origin is not allowed.'], 403);
        }
    }
    if ($method === 'GET' && in_array($route, ['contact', 'contact.json'], true)) {
        contactPage($route === 'contact.json');
    }
    $store = new Store();
    if ($route === 'join' && $method === 'POST') {
        $data = payload(4096);
        $token = $data->token ?? '';
        $password = $data->password ?? '';
        if (!is_string($token) || !preg_match('/\A[a-f0-9]{64}\z/', $token)) throw new ApiError(422, 'Invalid invitation.');
        if (!is_string($password) || strlen($password) < 12 || strlen($password) > 72 || str_contains($password, "\0")) {
            throw new ApiError(422, 'Use a 12–72 byte password.');
        }
        $hash = hash('sha256', $token);
        $invite = $store->query('SELECT * FROM invitations WHERE token_hash = ? AND expires_at > ?', [$hash, time()])->fetch();
        if (!$invite) throw new ApiError(410, 'This invitation expired or was already used.');
        $passwordHash = password_hash($password, PASSWORD_DEFAULT);
        $store->db->beginTransaction();
        try {
            if ($store->query('DELETE FROM invitations WHERE token_hash = ? AND expires_at > ?', [$hash, time()])->rowCount() !== 1) {
                throw new ApiError(410, 'This invitation expired or was already used.');
            }
            addAccount($store, ['username' => $invite['username'], 'role' => $invite['role'],
                'password_hash' => $passwordHash], bin2hex(random_bytes(32)));
            $session = createSession($store, $invite['username'], $invite['role']);
            $store->db->commit();
        } catch (Throwable $error) {
            $store->db->rollBack();
            if ($error instanceof PDOException && str_starts_with((string)$error->getCode(), '23')) {
                throw new ApiError(409, 'That username is already in use.');
            }
            throw $error;
        }
        respond($session, 201);
    }
    if ($route === 'session' && $method === 'POST') {
        $data = payload(4096);
        $username = $data->username ?? null;
        $password = $data->password ?? null;
        if (!is_string($username) || !is_string($password) || strlen($username) > 80 || strlen($password) > 72) {
            throw new ApiError(401, 'Invalid username or password.');
        }
        $account = signInAccount($store, $username);
        $valid = password_verify($password, $account['password_hash'] ?? '$2y$12$HX4M1QnSSE.4pQsC9TARXeH/BaLJWfrGJASaWqFCH5Ru8BItoTVIa');
        if (!$account || !$valid) throw new ApiError(401, 'Invalid username or password.');
        $store->db->beginTransaction();
        try {
            // Share the account reset lock without holding it during password verification.
            $store->db->exec('UPDATE site_revision SET revision = revision WHERE id = 1');
            $current = signInAccount($store, $account['username']);
            if (!$current || $current['account_id'] !== $account['account_id']
                || !hash_equals($current['password_hash'], $account['password_hash'])) {
                throw new ApiError(401, 'Invalid username or password.');
            }
            $store->query('DELETE FROM sessions WHERE expires_at <= ?', [time()]);
            $session = createSession($store, $current['username'], $current['role']);
            $store->db->commit();
        } catch (Throwable $error) {
            $store->db->rollBack();
            throw $error;
        }
        respond($session);
    }
    if ($route === 'account' && $method === 'DELETE') {
        changeAccount($store);
        respond(['deleted' => true]);
    }
    $account = session($store);
    if ($route === 'users' && $method === 'GET') {
        if ($account['role'] !== 'admin') throw new ApiError(403, 'Only admins can manage users.');
        respond(['currentUser' => $account['username'],
            'users' => $store->query('SELECT username, role FROM accounts ORDER BY username')->fetchAll()]);
    }
    if ($route === 'users' && in_array($method, ['PUT', 'DELETE'], true)) {
        if ($account['role'] !== 'admin') throw new ApiError(403, 'Only admins can manage users.');
        $data = payload(4096);
        $username = $data->username ?? null;
        $role = $method === 'PUT' ? ($data->role ?? '') : null;
        if (!is_string($username) || !preg_match('/\A[a-z0-9][a-z0-9_.-]{0,79}\z/', $username)
            || ($method === 'PUT' && !in_array($role, ['admin', 'editor', 'viewer'], true))) {
            throw new ApiError(422, 'Enter a valid username and role.');
        }
        changeAccount($store, $username, $role);
        respond((object)[]);
    }
    if ($route === 'invitations' && $method === 'POST') {
        if ($account['role'] !== 'admin') throw new ApiError(403, 'Only admins can invite users.');
        $data = payload(4096);
        $username = $data->username ?? '';
        $role = $data->role ?? '';
        if (!is_string($username) || !preg_match('/\A[a-z0-9][a-z0-9_.-]{0,79}\z/', $username)
            || !in_array($role, ['editor', 'viewer'], true)) throw new ApiError(422, 'Enter a valid username and role.');
        $token = bin2hex(random_bytes(32));
        $store->db->beginTransaction();
        try {
            // Serialize invitation issuance with account changes, without bumping the content revision.
            $store->db->exec('UPDATE site_revision SET revision = revision WHERE id = 1');
            if (session($store)['role'] !== 'admin') throw new ApiError(403, 'Only admins can invite users.');
            if ($store->query('SELECT 1 FROM accounts WHERE username = ?', [$username])->fetchColumn()) {
                throw new ApiError(409, 'That username is already in use.');
            }
            $store->query('DELETE FROM invitations WHERE username = ? OR expires_at <= ?', [$username, time()]);
            $store->insert('invitations', ['token_hash' => hash('sha256', $token), 'username' => $username,
                'role' => $role, 'expires_at' => time() + 86400]);
            $store->db->commit();
        } catch (Throwable $error) {
            $store->db->rollBack();
            throw $error;
        }
        respond(['token' => $token], 201);
    }
    if ($route === 'session' && $method === 'DELETE') {
        $store->query('DELETE FROM sessions WHERE token_hash = ?', [hash('sha256', substr($_SERVER['HTTP_AUTHORIZATION'], 7))]);
        respond((object)[]);
    }
    if (($route === 'project' || $route === 'published') && $method === 'GET') {
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $revision = $store->revision();
            $project = $store->project() + ['contentTimes' => $store->contentTimes()];
            if ($revision === $store->revision()) {
                putTag($revision);
                respond($route === 'published' ? ['project' => $project] : $project);
            }
        }
        throw new ApiError(409, 'The shared site is changing. Try loading it again.');
    }
    if ($route === 'render' && $method === 'POST') {
        $data = payload();
        if (!is_object($data->project ?? null)) throw new ApiError(422, 'A project is required.');
        $data->project->media = $store->media();
        if (!($data->compile ?? false)) respond(renderProject('normalize', $data->project));
        $input = ['project' => $data->project, 'catalog' => catalog($store, isset($data->templates) ? checkedTemplates($data->templates) : null)];
        if (isset($data->publicPathPrefix)) $input['publicPathPrefix'] = $data->publicPathPrefix;
        respond(renderProject('compile', $input));
    }
    if ($route === 'templates' && $method === 'GET') respond(templateSources($store));
    if ($route === 'assets' && $method === 'GET') respond(assetFiles($store));
    if ($route === 'backup' && $method === 'GET') {
        if ($account['role'] !== 'admin') throw new ApiError(403, 'Only admins can back up the site.');
        $revision = $store->revision();
        $snapshot = backup($store);
        if ($revision !== $store->revision()) throw new ApiError(409, 'The shared site changed during backup. Try again.');
        respond($snapshot);
    }
    if (preg_match('~\Amedia/([A-Za-z0-9][A-Za-z0-9_.-]{0,254})\z~D', $route, $match) && $method === 'GET') {
        $media = $store->query('SELECT m.mime_type, m.size, d.body FROM media m JOIN media_data d ON m.id = d.id WHERE m.filename = ?', [$match[1]])->fetch();
        if (!$media) throw new ApiError(404, 'Media file not found.');
        header('Content-Type: ' . $media['mime_type']);
        header('Content-Length: ' . $media['size']);
        echo base64_decode($media['body'], true);
        exit;
    }
    if ($method === 'GET') throw new ApiError(404, 'Endpoint not found.');
    if ($account['role'] === 'viewer') throw new ApiError(403, 'This account can only view the shared site.');
    $revision = expectedRevision();
    $result = match ("$method $route") {
        'PUT backup' => (function () use ($store, $revision, $account) {
            if ($account['role'] !== 'admin') throw new ApiError(403, 'Only admins can restore backups.');
            $input = payload(128 * 1024 * 1024);
            return $store->write($revision, function () use ($store, $input) {
                if (session($store)['role'] !== 'admin') throw new ApiError(403, 'Only admins can restore backups.');
                restore($store, $input);
                return (object)[];
            });
        })(),
        'PUT project' => saveAndPublish($store, $revision, payload()),
        'PUT templates', 'PUT customization' => (function () use ($store, $revision, $route, $account) {
            if ($account['role'] !== 'admin') throw new ApiError(403, 'Only admins can change templates and assets.');
            $input = payload(96 * 1024 * 1024);
            $templates = checkedTemplates($route === 'templates' ? $input : ($input->templates ?? null));
            $assets = $route === 'customization' ? checkedAssets($input->assets ?? null) : null;
            return $store->write($revision, function () use ($store, $templates, $assets) {
                if (session($store)['role'] !== 'admin') throw new ApiError(403, 'Only admins can change templates and assets.');
                validatePublicSite($store, $store->project(), $templates, $assets);
                $store->setMetadata('templates', jsonEncode($templates));
                if ($assets !== null) $store->setMetadata('assets', jsonEncode($assets));
                return (object)[];
            });
        })(),
        'POST media' => (function () use ($store, $revision) {
            $types = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp',
                'video/mp4' => 'mp4', 'video/webm' => 'webm', 'video/quicktime' => 'mov', 'video/ogg' => 'ogg'];
            $mime = $_SERVER['CONTENT_TYPE'] ?? '';
            $id = $_GET['id'] ?? '';
            $suggested = $_GET['filename'] ?? '';
            $original = $_GET['originalName'] ?? '';
            if (!isset($types[$mime]) || !is_string($id) || !preg_match('/\A[a-fA-F0-9-]{36}\z/', $id)
                || !is_string($suggested) || !preg_match('/\A[A-Za-z0-9][A-Za-z0-9_-]{0,120}\.[a-z]{3,4}\z/', $suggested)
                || !is_string($original) || strlen($original) > 1024 || !preg_match('//u', $original)) {
                throw new ApiError(422, 'Invalid media metadata.');
            }
            $bytes = body(32 * 1024 * 1024);
            if (!$bytes) throw new ApiError(422, 'The media file is empty.');
            return $store->write($revision, function () use ($store, $bytes, $suggested, $mime, $types, $id, $original) {
                if (session($store)['role'] === 'viewer') throw new ApiError(403, 'This account can only view the shared site.');
                $stem = pathinfo($suggested, PATHINFO_FILENAME);
                $filename = "$stem.{$types[$mime]}";
                for ($i = 2; $store->query('SELECT id FROM media WHERE LOWER(filename) = LOWER(?)', [$filename])->fetchColumn() !== false; $i++) {
                    $filename = "$stem-$i.{$types[$mime]}";
                }
                $record = ['id' => $id, 'filename' => $filename, 'mimeType' => $mime, 'originalName' => $original, 'size' => strlen($bytes)];
                $store->insertMedia($record);
                $store->insert('media_data', ['id' => $id, 'body' => base64_encode($bytes)]);
                return $record;
            });
        })(),
        default => throw new ApiError(404, 'Endpoint not found.'),
    };
    putTag($revision + 1);
    respond($result);
} catch (ApiError $error) {
    respond(['error' => $error->getMessage()], $error->status);
} catch (Throwable $error) {
    error_log('Webeasy API error: ' . get_class($error) . ' (' . $error->getCode() . ')');
    respond(['error' => 'The shared site operation failed.'], 500);
}
