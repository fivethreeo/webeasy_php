<?php
declare(strict_types=1);

require_once __DIR__ . '/RichText.php';
require_once __DIR__ . '/TemplateRenderer.php';

final class ProjectRenderer {
    private const LIMIT = 64 * 1024 * 1024;
    private const IMAGES = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
    private const VIDEOS = ['mp4', 'webm', 'mov', 'ogg'];
    private const RAW_SLOTS = ['content', 'navigation', 'html'];
    private array $ids = [], $images = [], $routes = [], $layouts = [], $documents = [];
    private int $requestBytes;
    private object $project, $partials;
    private string $homeHref, $newsPath, $newsLabel;
    private array $labels;
    private ?string $target = null;

    public function run(string $mode, mixed $input): object {
        $json = jsonEncode($input);
        if (strlen($json) > self::LIMIT) self::fail('Content request is missing or too large.');
        $input = jsonDecode($json);
        unset($json);
        self::rejectNul($input);
        $project = $this->project = $this->normalize($mode === 'normalize' ? $input : ($input->project ?? null));
        if ($mode === 'normalize') return (object)compact('project');
        if ($mode === 'references') {
            $paths = [];
            $this->mediaPaths($project, $paths);
            return (object)['referencedMedia' => array_keys($paths)];
        }
        if ($mode === 'document') {
            $this->target = $input->path;
            return $this->prepare($input);
        }
        if ($mode !== 'compile' && $mode !== 'prepare') throw new LogicException('Unknown renderer operation.');
        $renderRequest = $this->prepare($input);
        $files = $mode === 'compile'
            ? (new TemplateRenderer($renderRequest->partials, $renderRequest->rawSlots))->files($renderRequest->documents)
            : [];
        $paths = [];
        $this->mediaPaths($project, $paths);
        $referencedMedia = array_keys($paths);
        return (object)($mode === 'prepare' ? compact('project', 'renderRequest', 'files', 'referencedMedia')
            : compact('project', 'files', 'referencedMedia'));
    }

    private static function fail(string $message): never {
        throw new ApiError(422, $message);
    }

    private static function rejectNul(mixed $value): void {
        if (is_string($value) && str_contains($value, "\0")) self::fail('Content cannot contain embedded NUL characters.');
        if (is_array($value) || is_object($value)) {
            foreach ($value as $key => $child) {
                self::rejectNul($key);
                self::rejectNul($child);
            }
        }
    }

    private static function text(mixed $record, string $key, bool $required = false, bool $optional = false): string {
        if ($optional && (!is_object($record) || !property_exists($record, $key))) return '';
        $value = $record->$key ?? null;
        if (!is_string($value) || ($required && RichText::trim($value) === '')) self::fail("Missing $key.");
        return $value;
    }

    private static function list(mixed $record, string $key): array {
        if (!is_object($record) || !property_exists($record, $key)) return [];
        if (!is_array($record->$key)) self::fail("$key must be an ordered list.");
        return $record->$key;
    }

    private static function fields(mixed $record, array $required, array $optional = []): array {
        $fields = [];
        foreach ($required as $key) $fields[$key] = self::text($record, $key, true);
        foreach ($optional as $key) $fields[$key] = self::text($record, $key, false, true);
        return $fields;
    }

    private function identity(mixed $record): array {
        $id = self::text($record, 'id', true);
        if (!preg_match('/\A[A-Za-z0-9_-]+\z/', $id) || isset($this->ids[$id])) self::fail('Content IDs must be unique.');
        $this->ids[$id] = true;
        return ['id' => $id];
    }

    private static function slug(mixed $record): string {
        $slug = self::text($record, 'slug', true);
        if (!preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', $slug)) self::fail('Slugs use lowercase letters, numbers, and hyphens.');
        return $slug;
    }

    private static function date(mixed $record): string {
        $date = self::text($record, 'date', true);
        if (!preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $date, $parts)
            || !checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1] ?: 400)) {
            self::fail('Dates must be valid YYYY-MM-DD dates.');
        }
        return $date;
    }

    private static function coverFields(object $record): array {
        $fields = self::fields($record, [], ['coverMediaId', 'coverAlt']);
        if ($fields['coverMediaId'] !== '' && !preg_match('/\A[A-Za-z0-9_-]+\z/', $fields['coverMediaId'])) {
            self::fail('Invalid cover image ID.');
        }
        return $fields;
    }

    private function asides(object $record): array {
        $result = [];
        foreach (self::list($record, 'asides') as $aside) {
            $result[] = (object)($this->identity($aside) + self::fields($aside, [], ['heading'])
                + ['content' => RichText::sanitize(self::text($aside, 'content'))]);
        }
        return $result;
    }

    private function sections(object $record): array {
        $result = [];
        foreach (self::list($record, 'sections') as $section) {
            $result[] = (object)($this->identity($section) + self::fields($section, ['heading'], ['subheading'])
                + ['content' => RichText::sanitize(self::text($section, 'content')), 'asides' => $this->asides($section)]);
        }
        return $result;
    }

    private function pages(array $records, int $depth = 0): array {
        if ($depth > 64) self::fail('Content tree is too deep.');
        $result = [];
        $slugs = $depth === 0 ? array_fill_keys(
            ['news', 'assets', 'media', 'examples', 'components', 'editor', 'provision', 'catalog', 'content', 'index'], true) : [];
        foreach ($records as $page) {
            $slug = self::slug($page);
            if (isset($slugs[$slug])) self::fail("Duplicate or reserved page slug: $slug");
            $slugs[$slug] = true;
            $fields = $this->identity($page) + self::fields($page, ['title'], ['author', 'subtitle'])
                + self::fields($page, ['menuTitle']);
            $template = property_exists($page, 'templateId') ? self::text($page, 'templateId', true) : 'page';
            if (!preg_match('/\A[a-z][a-z0-9-]*\z/', $template)) self::fail('Invalid page layout ID.');
            $result[] = (object)($fields + [
                'slug' => $slug, 'templateId' => $template,
                'content' => RichText::sanitize(self::text($page, 'content')), 'date' => self::date($page),
            ] + self::coverFields($page) + [
                'sections' => $this->sections($page), 'asides' => $this->asides($page),
                'children' => $this->pages(self::list($page, 'children'), $depth + 1),
            ]);
        }
        return $result;
    }

    private function normalize(mixed $input): object {
        $version = $input->version ?? null;
        if (($version !== 1 && $version !== 1.0) || !is_array($input->pages ?? null) || !is_array($input->news ?? null)) {
            self::fail('Unsupported content project.');
        }
        $pages = $this->pages($input->pages);
        $news = $routes = [];
        foreach ($input->news as $item) {
            $date = self::date($item);
            $slug = self::slug($item);
            $route = "$date/$slug";
            if (isset($routes[$route])) self::fail("Duplicate news route: $route");
            $routes[$route] = true;
            $fields = $this->identity($item) + self::fields($item, ['title']);
            $content = self::text($item, property_exists($item, 'content') ? 'content' : 'shortContent');
            $news[] = (object)($fields + [
                'date' => $date, 'slug' => $slug, 'content' => RichText::sanitize($content),
                'shortContent' => RichText::sanitize(self::text($item, 'shortContent'), true),
                'sections' => $this->sections($item), 'asides' => $this->asides($item),
            ] + self::coverFields($item));
        }
        $media = $filenames = [];
        foreach (self::list($input, 'media') as $item) {
            $filename = self::text($item, 'filename', true);
            $extension = pathinfo($filename, PATHINFO_EXTENSION);
            if (!preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]+\.[a-z0-9]+\z/', $filename)
                || !in_array($extension, [...self::IMAGES, ...self::VIDEOS], true)) self::fail('Invalid managed media filename.');
            $size = $item->size ?? null;
            if ((!is_int($size) && !is_float($size)) || !is_finite($size) || $size < 1
                || $size > 9007199254740991 || floor($size) != $size) self::fail('Invalid media size.');
            if (isset($filenames[$filename])) self::fail('Duplicate media filename.');
            $filenames[$filename] = true;
            $record = (object)($this->identity($item) + ['filename' => $filename, 'size' => (int)$size]
                + self::fields($item, ['mimeType']) + ['originalName' => self::text($item, 'originalName')]);
            if (str_starts_with($record->mimeType, 'image/') && in_array($extension, self::IMAGES, true)) {
                $this->images[$record->id] = $record;
            }
            $media[] = $record;
        }
        $this->indexRoutes($pages);
        foreach ($this->routes as $entry) $this->cover($entry->record);
        foreach ($news as $item) $this->cover($item);
        $language = $input->language ?? 'en';
        if (!in_array($language, ['en', 'nb'], true)) self::fail('Choose a supported website language.');
        $newsLabel = $input->newsLabel ?? '';
        if (!is_string($newsLabel)) self::fail('The news label must be text.');
        $newsLabel = RichText::trim($newsLabel);
        $this->newsPath = self::newsSlug($newsLabel);
        foreach ($pages as $page) {
            if ($page->slug === $this->newsPath) self::fail('A page slug conflicts with the news section name.');
        }
        $homePageId = $input->homePageId ?? ($pages[0]->id ?? null);
        if ($homePageId !== null && (!is_string($homePageId) || !isset($this->routes[$homePageId]))) {
            self::fail('Choose an existing page for the homepage.');
        }
        return (object)(['version' => 1] + compact('pages', 'news', 'media', 'newsLabel', 'language', 'homePageId'));
    }

    private static function newsSlug(string $label): string {
        $letters = ['æ' => 'ae', 'Æ' => 'ae', 'ø' => 'o', 'Ø' => 'o', 'å' => 'a', 'Å' => 'a'];
        $slug = '';
        $offset = 0;
        while (strlen($slug) < 124 && preg_match('/[a-zA-Z0-9æÆøØåÅ]/u', $label, $match, PREG_OFFSET_CAPTURE, $offset)) {
            [$char, $index] = $match[0];
            if ($index > $offset && $slug !== '') $slug .= '-';
            $slug .= $letters[$char] ?? strtolower($char);
            $offset = $index + strlen($char);
        }
        return $slug === '' ? 'news' : $slug;
    }

    private function indexRoutes(array $pages, string $prefix = '', array $ancestors = []): void {
        foreach ($pages as $record) {
            $route = $prefix . $record->slug . '/';
            if (strlen($route) > self::LIMIT) self::fail('Generated path is too large.');
            $this->routes[$record->id] = (object)compact('record', 'route', 'ancestors');
            $this->indexRoutes($record->children, $route, [...$ancestors, $record]);
        }
    }

    private function cover(object $record): ?object {
        $id = $record->coverMediaId ?? '';
        if ($id === '') return null;
        $image = $this->images[$id] ?? self::fail('Choose an existing managed image for the cover.');
        return (object)['src' => "media/$image->filename", 'alt' => $record->coverAlt];
    }

    private function mediaPaths(mixed $record, array &$paths, int $depth = 0): void {
        if ($depth > 192) self::fail('Content tree is too deep.');
        if (is_array($record)) {
            foreach ($record as $item) $this->mediaPaths($item, $paths, $depth + 1);
        } elseif (is_object($record)) {
            if ($cover = $this->cover($record)) $paths[$cover->src] = true;
            foreach ($record as $key => $value) {
                if ($key === 'content' || $key === 'shortContent') RichText::mediaPaths($value, $paths);
                elseif (is_array($value)) $this->mediaPaths($value, $paths, $depth + 1);
            }
        }
    }

    private function prepare(object $input): object {
        $this->homeHref = self::publicPrefix($input);
        $this->partials = new stdClass();
        $catalog = $input->catalog ?? null;
        if (!is_array($catalog->templates ?? null) || !is_array($catalog->components ?? null)) {
            self::fail('Invalid template catalog.');
        }
        foreach (['templates', 'components'] as $group) {
            foreach ($catalog->$group as $entry) {
                $id = self::text($entry, 'id', true);
                if (isset($this->partials->$id)) self::fail('Template IDs must be unique across the catalog.');
                $this->partials->$id = self::text($entry, 'source');
                if ($group === 'templates' && ($entry->pageLayout ?? false) === true) $this->layouts[$id] = true;
            }
        }
        $request = ['partials' => $this->partials, 'documents' => [], 'rawSlots' => self::RAW_SLOTS];
        $this->requestBytes = strlen(jsonEncode($request));
        if ($this->requestBytes > self::LIMIT) self::fail('Render request is missing or too large.');
        $nb = $this->project->language === 'nb';
        $label = $this->project->newsLabel;
        $this->newsLabel = $label !== '' ? $label : ($nb ? 'Nyheter' : 'News');
        $this->labels = [
            'home' => $nb ? 'Hjem' : 'Home', 'news' => $this->newsLabel, 'newsPath' => $this->newsPath,
            'archive' => $nb ? 'Arkiv' : 'Archive', 'noNews' => $nb ? 'Ingen nyheter ennå.' : 'No news yet.',
            'breadcrumb' => $nb ? 'Brødsmulesti' : 'Breadcrumb', 'navigation' => $nb ? 'Navigasjon' : 'Navigation',
            'mainMenu' => $nb ? 'Hovedmeny' : 'Main menu', 'footerMenu' => $nb ? 'Bunnmeny' : 'Footer menu',
            'moreInformation' => $nb ? 'Mer informasjon' : 'More information',
        ];
        foreach ($this->routes as $entry) {
            $path = $entry->route . 'index.html';
            if ($this->includes($path)) $this->pageDocument($entry, $path, true);
        }
        $home = $this->routes[$this->project->homePageId] ?? null;
        if ($this->target === null || str_starts_with($this->target, "$this->newsPath/")
            || ($this->target === 'index.html' && !$home)) {
            $listing = $this->newsDocuments();
        }
        if ($this->includes('index.html')) {
            if ($home) $this->pageDocument($home, 'index.html', false);
            else $this->document($this->newsLabel, $this->listing($listing), 'index.html', null, $listing);
        }
        $request['documents'] = $this->documents;
        return (object)$request;
    }

    private function includes(string $path): bool {
        return $this->target === null || $this->target === $path;
    }

    private static function publicPrefix(object $input): string {
        $path = property_exists($input, 'publicPathPrefix') ? $input->publicPathPrefix : '';
        if (!is_string($path)) self::fail('Publishing paths must be text.');
        $path = RichText::trim($path);
        if (strlen($path) > 512) self::fail('Publishing paths are too long.');
        if ($path === '') return './';
        if ($path === '/') return '/';
        if (!preg_match('~\A/?[A-Za-z0-9._-]+(?:/[A-Za-z0-9._-]+)*/?\z~', $path)
            || preg_match('~(?:\A|/)\.{1,2}(?:/|\z)~', $path)) {
            self::fail('Use a public path such as /host/site/, without a hostname, query or parent segments.');
        }
        return '/' . trim($path, '/') . '/';
    }

    private function compose(string $template, array $values): object {
        return (object)['$render' => $template, 'values' => (object)($values + ['t' => (object)$this->labels])];
    }

    private function pageLink(object $page): array {
        return array_intersect_key((array)$page, array_flip(['id', 'title', 'menuTitle', 'slug', 'date']))
            + ['href' => $this->routes[$page->id]->route];
    }

    private function asideData(array $asides): array {
        return array_map(function (object $aside): object {
            $html = RichText::render($aside->content, $this->homeHref);
            $content = $this->compose('aside-content', [
                'heading' => $aside->heading, 'content' => $this->compose('rich-content', compact('html')),
            ]);
            return (object)(compact('html', 'content') + (array)$aside);
        }, $asides);
    }

    private function recordData(object $record): array {
        $sections = $used = [];
        foreach ($record->sections as $section) {
            $html = RichText::render($section->content, $this->homeHref);
            $asides = $this->asideData($section->asides);
            $values = compact('html', 'asides') + [
                'hasAsides' => $asides !== [], 'content' => $this->compose('rich-content', compact('html')),
            ];
            $data = [
                'headingId' => RichText::headingId($section->heading, $used),
                'subheading' => RichText::trim($section->subheading),
            ] + $values + (array)$section;
            $data['content'] = $this->compose('section-content',
                ['content' => $this->compose('with-asides', $values)] + $data);
            $sections[] = (object)$data;
        }
        $html = RichText::render($record->content, $this->homeHref);
        $asides = $this->asideData($record->asides);
        $cover = $this->cover($record);
        $isLandingCover = ($record->templateId ?? '') === 'landing-page' && $cover !== null;
        $fields = compact('html', 'sections', 'asides', 'cover', 'isLandingCover') + [
            'content' => $this->compose('main-content', compact('html', 'sections')),
            'children' => array_map(fn(object $child): object => (object)$this->pageLink($child), $record->children ?? []),
            'hasAsides' => $asides !== [],
        ] + (array)$record + ['author' => '', 'subtitle' => ''];
        $fields['content'] = $this->compose('body', $isLandingCover ? ['cover' => null] + $fields : $fields);
        return $fields;
    }

    private function subpages(array $pages, object $entry, array $active): array {
        $result = [];
        foreach ($pages as $page) {
            $children = $this->subpages($page->children, $entry, $active);
            if ($page->id === $this->project->homePageId) {
                array_push($result, ...$children);
                continue;
            }
            $result[] = (object)[
                'id' => $page->id, 'title' => $page->title, 'menuTitle' => $page->menuTitle,
                'href' => $this->routes[$page->id]->route, 'active' => isset($active[$page->id]),
                'current' => $page->id === $entry->record->id, 'hasChildren' => $children !== [], 'children' => $children,
            ];
        }
        return $result;
    }

    private function pageDocument(object $entry, string $path, bool $breadcrumbs): void {
        $page = $entry->record;
        $template = $page->templateId;
        if ($template !== 'page' && !isset($this->layouts[$template])) self::fail("Unavailable page layout: $template");
        if (!isset($this->partials->$template)) self::fail("Template is missing: $template");
        $active = array_fill_keys(array_column([...$entry->ancestors, $page], 'id'), true);
        $subpages = $this->subpages(($entry->ancestors[0] ?? $page)->children, $entry, $active);
        $pageData = $this->recordData($page);
        $content = $this->compose('page-content', [
            'menuTitle' => $page->menuTitle, 'hasSubpages' => $subpages !== [], 'subpages' => $subpages,
            'hasBreadcrumbs' => $breadcrumbs && $entry->ancestors !== [],
            'breadcrumbs' => array_map(fn(object $ancestor): object => (object)$this->pageLink($ancestor), $entry->ancestors),
            'content' => $this->compose($template, $pageData),
        ]);
        $this->document($page->title, $content, $path, $entry, ['page' => (object)$pageData]);
    }

    private function document(string $title, object $content, string $path, ?object $entry, array $extra): void {
        if (!$this->includes($path)) return;
        $current = $entry->record->id ?? null;
        $active = $entry->ancestors[0]->id ?? $current;
        $home = $this->project->homePageId;
        $newsCurrent = $path === "$this->newsPath/index.html" || ($path === 'index.html' && !$this->routes);
        $menu = [];
        foreach ($this->project->pages as $page) {
            if ($page->id !== $home) $menu[] = (object)($this->pageLink($page)
                + ['active' => $page->id === $active, 'current' => $page->id === $current]);
        }
        $nav = compact('newsCurrent', 'menu') + [
            'homeHref' => $this->homeHref, 'homeCurrent' => $current !== null && $home === $current,
            'newsActive' => $newsCurrent || str_starts_with($path, "$this->newsPath/"),
        ];
        $depth = substr_count($path, '/');
        $values = compact('title', 'content') + $nav + [
            'lang' => $this->project->language, 't' => (object)$this->labels,
            'hasLandingCover' => ($entry->record->templateId ?? '') === 'landing-page' && $this->cover($entry->record) !== null,
            'baseHref' => $depth ? str_repeat('../', $depth) : './',
            'navigation' => $this->compose('site-header', $nav),
        ] + $extra;
        $document = (object)['path' => $path, 'template' => 'master', 'values' => (object)$values];
        $this->requestBytes += strlen(jsonEncode($document)) + (int)($this->documents !== []);
        if ($this->requestBytes > self::LIMIT) self::fail('Render request is missing or too large.');
        $this->documents[] = $document;
    }

    private function listing(array $values): object {
        return $this->compose('news-index', $values + ['content' => $this->compose('news-list', $values)]);
    }

    private function newsDocuments(): array {
        $news = $this->project->news;
        usort($news, static fn(object $a, object $b): int => strcmp($b->date, $a->date) ?: strcmp($a->slug, $b->slug));
        $groups = $allItems = [];
        $directory = "$this->newsPath/";
        $articleOnly = $this->target !== null && preg_match('~/\d{4}-\d{2}-\d{2}/[^/]+/index\.html\z~', $this->target);
        foreach ($news as $item) {
            $href = "$directory$item->date/$item->slug/";
            if ($this->includes($href . 'index.html')) {
                $article = $this->recordData($item);
                $this->document($item->title, $this->compose('news', $article), $href . 'index.html',
                    null, ['news' => (object)$article]);
            }
            if ($articleOnly) continue;
            $summary = (object)(array_intersect_key((array)$item, array_flip(['id', 'title', 'date', 'slug', 'shortContent']))
                + ['html' => RichText::render($item->shortContent, $this->homeHref), 'cover' => $this->cover($item), 'href' => $href]);
            $allItems[] = $summary;
            $groups[substr($item->date, 0, 4)][substr($item->date, 5, 2)][] = $summary;
        }
        if ($articleOnly) return [];
        $names = explode(' ', $this->project->language === 'nb'
            ? 'Januar Februar Mars April Mai Juni Juli August September Oktober November Desember'
            : 'January February March April May June July August September October November December');
        $years = [];
        foreach ($groups as $year => $months) {
            $year = (string)$year;
            $links = [];
            $count = 0;
            foreach ($months as $month => $items) {
                $label = $names[(int)$month - 1] . " $year";
                $links[] = (object)['label' => $label, 'href' => substr("$directory$year/$month/", 0, 63), 'count' => count($items)];
                $count += count($items);
            }
            $years[] = (object)['label' => $year, 'href' => substr("$directory$year/", 0, 63), 'count' => $count, 'months' => $links];
        }
        $homeCrumb = (object)['label' => $this->newsLabel, 'href' => $directory];
        foreach ($groups as $year => $months) {
            $title = (string)$year;
            $crumbs = [$homeCrumb];
            $items = array_merge(...array_values($months));
            $this->document($title, $this->compose('news-archive', compact('title', 'crumbs', 'years', 'items')),
                substr("$directory$year/index.html", 0, 63), null, []);
            $crumbs[] = (object)['label' => $title, 'href' => substr("$directory$year/", 0, 63)];
            foreach ($months as $month => $items) {
                $title = $names[(int)$month - 1] . " $year";
                $this->document($title, $this->compose('news-archive', compact('title', 'crumbs', 'years', 'items')),
                    substr("$directory$year/$month/index.html", 0, 63), null, []);
            }
        }
        $values = compact('years', 'allItems') + ['hasYears' => $years !== [], 'items' => array_slice($allItems, 0, 3)];
        $this->document($this->newsLabel, $this->listing($values), $directory . 'index.html', null, $values);
        return $values;
    }
}
