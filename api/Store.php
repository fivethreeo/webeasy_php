<?php
declare(strict_types=1);

final class ApiError extends RuntimeException {
    public function __construct(public readonly int $status, string $message) {
        parent::__construct($message);
    }
}

function jsonEncode(mixed $value): string {
    return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function jsonDecode(string $value): mixed {
    return json_decode($value, false, 512, JSON_THROW_ON_ERROR);
}

final class Store {
    public readonly PDO $db;
    public readonly string $driver;
    public readonly string $root;

    public function __construct() {
        $this->root = getenv('WEBEASY_DATA_DIR') ?: dirname(__DIR__) . '/var';
        $configFile = __DIR__ . '/database.json';
        $config = is_file($configFile) ? jsonDecode(file_get_contents($configFile)) : null;
        $dsn = $config ? $config->dsn : (getenv('WEBEASY_DSN') ?: 'sqlite');
        $this->db = new PDO($dsn === 'sqlite' ? "sqlite:{$this->root}/webeasy.sqlite" : $dsn,
            $config ? $config->user : (getenv('WEBEASY_DB_USER') ?: null),
            $config ? $config->password : (getenv('WEBEASY_DB_PASSWORD') ?: null),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $this->driver = $this->db->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($this->driver === 'sqlite') {
            $this->db->exec('PRAGMA foreign_keys = ON');
            $this->db->exec('PRAGMA busy_timeout = 5000');
        }
    }

    public function query(string $sql, array $args = []): PDOStatement {
        $statement = $this->db->prepare($sql);
        $statement->execute($args);
        return $statement;
    }

    public function insert(string $table, array $record): void {
        $columns = array_keys($record);
        $this->query("INSERT INTO $table (" . implode(',', $columns) . ') VALUES ('
            . implode(',', array_fill(0, count($columns), '?')) . ')', array_values($record));
    }

    public function initialize(): void {
        $schema = file_get_contents(dirname(__DIR__) . '/shared/storage.sql');
        // Foreign keys require their targets to exist at CREATE time on PostgreSQL and MySQL.
        $start = strpos($schema, 'CREATE TABLE IF NOT EXISTS media');
        $schema = substr($schema, $start) . substr($schema, 0, $start);
        $schema = preg_replace('/\bkey TEXT PRIMARY KEY/', 'name TEXT PRIMARY KEY', $schema);
        if ($this->driver !== 'sqlite') {
            $schema = preg_replace_callback('/\((\w+_id) IS NOT NULL\)/',
                fn($match) => "(CASE WHEN {$match[1]} IS NOT NULL THEN 1 ELSE 0 END)", $schema);
        }
        if ($this->driver === 'mysql') {
            $schema = preg_replace('/CREATE UNIQUE INDEX.*?;\n/', '', $schema);
            $schema = preg_replace('/\b(id|parent_id|page_id|news_id|section_id|cover_media_id|name|filename|slug|date) TEXT\b/',
                '$1 VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin', $schema);
            $schema = str_replace("position INTEGER NOT NULL CHECK (position >= 0)\n);\nCREATE TABLE IF NOT EXISTS news",
                "position INTEGER NOT NULL CHECK (position >= 0),\n    parent_key VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin GENERATED ALWAYS AS (COALESCE(parent_id, '')) STORED,\n    UNIQUE(parent_key, slug)\n);\nCREATE TABLE IF NOT EXISTS news", $schema);
            $schema = preg_replace('/\bTEXT NOT NULL DEFAULT (\'[^\']*\')/', 'TEXT NOT NULL', $schema);
            $schema = preg_replace('/\bTEXT\b/', 'LONGTEXT', $schema);
            // MySQL ignores inline REFERENCES; use separate, enforced foreign keys.
            $schema = preg_replace_callback('/CREATE TABLE IF NOT EXISTS \w+ \([\s\S]*?\n\);/', function ($match) {
                $keys = [];
                $table = preg_replace_callback('/^\s*(\w+)\s+([^\n]*?) REFERENCES (\w+)\(id\) ON DELETE (CASCADE|SET NULL)(,?)$/m',
                    function ($column) use (&$keys) {
                        $keys[] = "FOREIGN KEY ({$column[1]}) REFERENCES {$column[3]}(id) ON DELETE {$column[4]}";
                        return "    {$column[1]} {$column[2]}{$column[5]}";
                    }, $match[0]);
                return substr($table, 0, -3) . ($keys ? ",\n    " . implode(",\n    ", $keys) : '') . "\n) ENGINE=InnoDB;";
            }, $schema);
        }
        $largeText = $this->driver === 'mysql' ? 'LONGTEXT' : 'TEXT';
        $schema .= "
            CREATE TABLE IF NOT EXISTS media_data (
                id VARCHAR(255) PRIMARY KEY, body $largeText NOT NULL
            );
            CREATE TABLE IF NOT EXISTS site_revision (id INTEGER PRIMARY KEY, revision INTEGER NOT NULL);
            CREATE TABLE IF NOT EXISTS accounts (
                username VARCHAR(80) PRIMARY KEY, password_hash VARCHAR(255) NOT NULL,
                role VARCHAR(16) NOT NULL CHECK (role IN ('admin','editor','viewer'))
            );
            CREATE TABLE IF NOT EXISTS account_ids (
                username VARCHAR(80) PRIMARY KEY, account_id CHAR(64) NOT NULL UNIQUE,
                FOREIGN KEY (username) REFERENCES accounts(username) ON DELETE CASCADE
            );
            CREATE TABLE IF NOT EXISTS deleted_accounts (account_id CHAR(64) PRIMARY KEY);
            CREATE TABLE IF NOT EXISTS sessions (
                token_hash CHAR(64) PRIMARY KEY, username VARCHAR(80) NOT NULL,
                expires_at BIGINT NOT NULL, FOREIGN KEY (username) REFERENCES accounts(username) ON DELETE CASCADE
            );
            CREATE TABLE IF NOT EXISTS invitations (
                token_hash CHAR(64) PRIMARY KEY, username VARCHAR(80) NOT NULL UNIQUE,
                role VARCHAR(16) NOT NULL, expires_at BIGINT NOT NULL
            );";
        foreach (explode(';', $schema) as $sql) {
            if (trim($sql) !== '') $this->db->exec($sql);
        }
    }

    public function revision(): int {
        return (int)$this->query('SELECT revision FROM site_revision WHERE id = 1')->fetchColumn();
    }

    public function write(int $revision, callable $callback): mixed {
        $this->db->beginTransaction();
        try {
            if ($this->query('UPDATE site_revision SET revision = revision + 1 WHERE id = 1 AND revision = ?', [$revision])->rowCount() !== 1) {
                throw new ApiError(409, 'The shared site changed. Reload it before saving.');
            }
            $result = $callback();
            $this->db->commit();
            return $result;
        } catch (Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }
    }

    public function metadata(string $key): ?string {
        $value = $this->query('SELECT value FROM metadata WHERE name = ?', [$key])->fetchColumn();
        return $value === false ? null : $value;
    }

    public function setMetadata(string $key, string $value): void {
        $this->query('DELETE FROM metadata WHERE name = ?', [$key]);
        $this->insert('metadata', ['name' => $key, 'value' => $value]);
    }

    public function media(): array {
        return array_map(static fn($row) => ['id' => $row['id'], 'filename' => $row['filename'], 'mimeType' => $row['mime_type'],
            'originalName' => $row['original_name'], 'size' => (int)$row['size']],
            $this->query('SELECT * FROM media ORDER BY filename')->fetchAll());
    }

    public function insertMedia(array $record): void {
        $this->insert('media', ['id' => $record['id'], 'filename' => $record['filename'], 'mime_type' => $record['mimeType'],
            'original_name' => $record['originalName'], 'size' => $record['size']]);
    }

    private function related(string $owner, string $id): array {
        $asides = fn($type, $key) => $this->query("SELECT id, heading, content FROM asides WHERE {$type}_id = ? ORDER BY position", [$key])->fetchAll();
        $sections = $this->query("SELECT id, heading, subheading, content FROM sections WHERE {$owner}_id = ? ORDER BY position", [$id])->fetchAll();
        foreach ($sections as &$section) $section['asides'] = $asides('section', $section['id']);
        return ['sections' => $sections, 'asides' => $asides($owner, $id)];
    }

    private function readPages(?string $parent = null): array {
        $query = $parent === null
            ? $this->query('SELECT * FROM pages WHERE parent_id IS NULL ORDER BY position')
            : $this->query('SELECT * FROM pages WHERE parent_id = ? ORDER BY position', [$parent]);
        return array_map(fn($p) => [
            'id' => $p['id'], 'title' => $p['title'], 'menuTitle' => $p['menu_title'], 'templateId' => $p['template_id'],
            'slug' => $p['slug'], 'content' => $p['content'], 'date' => $p['date'], 'author' => $p['author'],
            'subtitle' => $p['subtitle'], 'coverMediaId' => $p['cover_media_id'] ?? '', 'coverAlt' => $p['cover_alt'],
            'children' => $this->readPages($p['id']),
        ] + $this->related('page', $p['id']), $query->fetchAll());
    }

    public function project(): array {
        return ['version' => 1, 'homePageId' => $this->metadata('home_page_id') ?: null, 'language' => $this->metadata('language') ?? 'en',
            'newsLabel' => $this->metadata('news_label') ?? '', 'pages' => $this->readPages(),
            'news' => array_map(fn($n) => ['id' => $n['id'], 'title' => $n['title'], 'slug' => $n['slug'], 'date' => $n['date'],
                'shortContent' => $n['short_content'], 'content' => $n['content'], 'coverMediaId' => $n['cover_media_id'] ?? '',
                'coverAlt' => $n['cover_alt']] + $this->related('news', $n['id']),
                $this->query('SELECT * FROM news ORDER BY date DESC, slug')->fetchAll()), 'media' => $this->media()];
    }

    public function contentTimes(): object {
        return jsonDecode($this->metadata('content_times') ?? '{}');
    }

    private function contentRecords(array $project): array {
        $records = [];
        $pages = function (array $items, ?string $parent) use (&$pages, &$records): void {
            foreach ($items as $item) {
                $children = $item['children'];
                unset($item['children']);
                $records['page:' . $item['id']] = [$item, $parent];
                $pages($children, $item['id']);
            }
        };
        $pages($project['pages'], null);
        foreach ($project['news'] as $item) $records['news:' . $item['id']] = $item;
        return $records;
    }

    public function recordContentTimes(array $previous): object {
        $before = $this->contentRecords($previous);
        $history = $this->contentTimes();
        $times = new stdClass();
        $now = (int)floor(microtime(true) * 1000);
        foreach ($this->contentRecords($this->project()) as $key => $record) {
            if (!isset($before[$key])) {
                $times->$key = (object)['createdAt' => $now, 'updatedAt' => $now];
            } elseif ($before[$key] !== $record) {
                $times->$key = (object)['updatedAt' => $now];
                if (isset($history->$key->createdAt)) $times->$key->createdAt = $history->$key->createdAt;
            } elseif (isset($history->$key)) {
                $times->$key = $history->$key;
            }
        }
        $this->setMetadata('content_times', jsonEncode($times));
        return $times;
    }

    public function restoreContentTimes(mixed $history): void {
        if (!is_object($history)) throw new ApiError(422, 'Invalid content timestamps.');
        $times = new stdClass();
        foreach ($this->contentRecords($this->project()) as $key => $_) {
            if (!isset($history->$key)) continue;
            $record = $history->$key;
            if (!is_object($record)) throw new ApiError(422, 'Invalid content timestamps.');
            $entry = new stdClass();
            foreach (['createdAt', 'updatedAt'] as $field) {
                if (!isset($record->$field)) continue;
                if (!is_int($record->$field) || $record->$field < 0 || $record->$field > 253402300799999) {
                    throw new ApiError(422, 'Invalid content timestamps.');
                }
                $entry->$field = $record->$field;
            }
            $times->$key = $entry;
        }
        $this->setMetadata('content_times', jsonEncode($times));
    }

    private function writeAsides(object $record, string $owner, string $id): void {
        foreach ($record->asides ?? [] as $position => $aside) {
            $this->insert('asides', ['id' => $aside->id, $owner . '_id' => $id,
                'heading' => $aside->heading ?? '', 'content' => $aside->content, 'position' => $position]);
        }
    }

    private function writeRelated(object $record, string $owner): void {
        $this->writeAsides($record, $owner, $record->id);
        foreach ($record->sections as $position => $section) {
            $this->insert('sections', ['id' => $section->id, $owner . '_id' => $record->id, 'heading' => $section->heading,
                'subheading' => $section->subheading ?? '', 'content' => $section->content, 'position' => $position]);
            $this->writeAsides($section, 'section', $section->id);
        }
    }

    private function writePages(array $pages, ?string $parent): void {
        foreach ($pages as $position => $p) {
            $this->insert('pages', ['id' => $p->id, 'parent_id' => $parent, 'title' => $p->title, 'menu_title' => $p->menuTitle,
                'template_id' => $p->templateId ?? 'page', 'slug' => $p->slug, 'content' => $p->content, 'date' => $p->date,
                'author' => $p->author ?? '', 'subtitle' => $p->subtitle ?? '', 'cover_media_id' => ($p->coverMediaId ?? '') ?: null,
                'cover_alt' => $p->coverAlt ?? '', 'position' => $position]);
            $this->writeRelated($p, 'page');
            $this->writePages($p->children, $p->id);
        }
    }

    public function saveProject(object $project): void {
        foreach (['asides', 'sections', 'pages', 'news'] as $table) $this->db->exec("DELETE FROM $table");
        $this->writePages($project->pages, null);
        foreach ($project->news as $n) {
            $this->insert('news', ['id' => $n->id, 'title' => $n->title, 'slug' => $n->slug, 'date' => $n->date,
                'short_content' => $n->shortContent, 'content' => $n->content, 'cover_media_id' => ($n->coverMediaId ?? '') ?: null,
                'cover_alt' => $n->coverAlt ?? '']);
            $this->writeRelated($n, 'news');
        }
        $this->setMetadata('language', $project->language ?? 'en');
        $this->setMetadata('news_label', $project->newsLabel ?? '');
        $this->setMetadata('home_page_id', $project->homePageId ?? '');
    }
}
