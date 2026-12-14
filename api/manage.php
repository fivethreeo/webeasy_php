<?php
declare(strict_types=1);

require __DIR__ . '/Application.php';

if (PHP_SAPI !== 'cli') exit(1);

function backupAccounts(mixed $input): array {
    if (!is_array($input)) throw new RuntimeException('This backup does not contain user accounts.');
    $accounts = $ids = [];
    foreach ($input as $record) {
        $username = $record->username ?? null;
        $role = $record->role ?? null;
        $hash = $record->password_hash ?? null;
        if (!is_string($username) || !preg_match('/\A[a-z0-9][a-z0-9_.-]{0,79}\z/', $username)
            || isset($accounts[$username]) || !in_array($role, ['admin','editor','viewer'], true)
            || !is_string($hash) || strlen($hash) > 255 || password_get_info($hash)['algo'] === null) {
            throw new RuntimeException('The backup has an invalid or duplicate user account.');
        }
        $id = $record->account_id ?? legacyAccountId($username);
        if (!is_string($id) || !preg_match('/\A[a-f0-9]{64}\z/', $id) || isset($ids[$id])) {
            throw new RuntimeException('The backup has an invalid or duplicate account ID.');
        }
        $ids[$id] = true;
        $accounts[$username] = ['username' => $username, 'role' => $role, 'password_hash' => $hash, 'account_id' => $id];
    }
    return $accounts;
}

try {
    $command = $argv[1] ?? '';
    if ($command === 'init') {
        $root = getenv('WEBEASY_DATA_DIR') ?: dirname(__DIR__) . '/var';
        if (!is_dir($root) && !mkdir($root, 0700, true)) throw new RuntimeException('Cannot create the data directory.');
        $store = new Store();
        $store->initialize();
        seed($store);
        echo "Shared site initialized.\n";
    } elseif ($command === 'account') {
        [$username, $role] = [$argv[2] ?? '', $argv[3] ?? ''];
        if (!preg_match('/\A[a-z0-9][a-z0-9_.-]{0,79}\z/', $username) || !in_array($role, ['admin','editor','viewer'], true)) {
            throw new RuntimeException('Use account USERNAME admin|editor|viewer; supply the password on stdin.');
        }
        $password = rtrim(stream_get_line(STDIN, 1024, "\n") ?: '', "\r");
        if (strlen($password) < 12 || strlen($password) > 72 || str_contains($password, "\0")) throw new RuntimeException('Use a 12–72 byte password.');
        $store = new Store();
        $store->db->beginTransaction();
        $store->db->exec('UPDATE site_revision SET revision = revision WHERE id = 1');
        $existing = $store->query('SELECT a.username, i.account_id FROM accounts a LEFT JOIN account_ids i
            ON i.username = a.username WHERE a.username = ?', [$username])->fetch();
        $id = $existing ? ($existing['account_id'] ?? legacyAccountId($existing['username'])) : bin2hex(random_bytes(32));
        $store->query('DELETE FROM accounts WHERE username = ?', [$username]);
        addAccount($store, ['username' => $username, 'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            'role' => $role], $id);
        $store->db->commit();
        echo "Account updated; previous sessions revoked.\n";
    } elseif ($command === 'import-customization' && count($argv) === 2) {
        $limit = 96 * 1024 * 1024;
        $bytes = stream_get_contents(STDIN, $limit + 1);
        if ($bytes === false || strlen($bytes) > $limit) throw new RuntimeException('Customization payload is too large.');
        $input = jsonDecode($bytes);
        $templates = checkedTemplates($input->templates ?? null);
        $assets = checkedAssets($input->assets ?? null);
        foreach (['editor.css', 'editor.js', 'editor.js.LICENSE.txt', 'field.css', 'field.js',
            'field.js.LICENSE.txt', 'generator.js', 'generator.js.LICENSE.txt'] as $name) {
            if (isset($assets->{"assets/$name"})) throw new RuntimeException('Cannot replace a native editor resource.');
        }
        $store = new Store();
        $revision = $store->revision();
        if ($revision < 1) throw new RuntimeException('Initialize the site before importing customization.');
        $catalog = catalog($store, $templates);
        $expected = [];
        foreach (['templates', 'components'] as $group) {
            foreach ($catalog->{$group} as $entry) $expected["webeasy_templates/$group/{$entry->id}.html"] = true;
        }
        foreach ($templates as $path => $source) {
            if (!isset($expected[$path]) || trim($source) === '') throw new RuntimeException('Unknown or empty template.');
        }
        renderProject('compile', ['project' => $store->project(), 'catalog' => $catalog]);
        $store->write($revision, function () use ($store, $templates, $assets) {
            $store->setMetadata('templates', jsonEncode($templates));
            $store->setMetadata('assets', jsonEncode($assets));
        });
        echo "Customization replaced.\n";
    } elseif ($command === 'restore-site' && (count($argv) === 3 || (count($argv) === 4 && $argv[3] === '--accounts'))) {
        $store = new Store();
        $revision = $store->revision();
        if ($revision < 1) throw new RuntimeException('Initialize the target site before restoring.');
        if (!is_file($argv[2]) || ($bytes = file_get_contents($argv[2])) === false) {
            throw new RuntimeException('Cannot read the backup file.');
        }
        $snapshot = jsonDecode($bytes);
        if (!is_object($snapshot)) throw new RuntimeException('Invalid shared-site backup.');
        $accounts = isset($argv[3]) ? backupAccounts($snapshot->accounts ?? null) : null;
        $deletions = $accounts === null ? [] : ($snapshot->deleted_accounts ?? []);
        if (!is_array($deletions)) throw new RuntimeException('Invalid account deletion history.');
        foreach ($deletions as $id) {
            if (!is_string($id) || !preg_match('/\A[a-f0-9]{64}\z/', $id)) {
                throw new RuntimeException('Invalid account deletion history.');
            }
        }
        $store->write($revision, function () use ($store, $snapshot, $accounts, $deletions) {
            restore($store, $snapshot);
            if ($accounts !== null) {
                $deleted = array_fill_keys($store->query('SELECT account_id FROM deleted_accounts')->fetchAll(PDO::FETCH_COLUMN), true);
                foreach ($deletions as $id) {
                    if (!isset($deleted[$id])) $store->insert('deleted_accounts', ['account_id' => $id]);
                    $deleted[$id] = true;
                }
                $store->db->exec('DELETE FROM sessions');
                $store->db->exec('DELETE FROM invitations');
                $store->db->exec('DELETE FROM accounts');
                foreach ($accounts as $account) {
                    $id = $account['account_id'];
                    unset($account['account_id']);
                    if (!isset($deleted[$id])) addAccount($store, $account, $id);
                }
            }
        });
        echo $accounts === null ? "Site content restored; accounts were not changed.\n"
            : "Site content and accounts restored; sessions and invitations revoked.\n";
    } else {
        throw new RuntimeException('Use init, account USERNAME ROLE, import-customization, or restore-site BACKUP.json [--accounts].');
    }
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}
