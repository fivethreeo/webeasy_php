<?php
declare(strict_types=1);

use MensBeam\HTML\Parser;
use MensBeam\HTML\Parser\{Config, Data, OpenElementsStack, TemplateInsertionModesStack, Tokenizer, TreeConstructor};
use Rowbot\URL\URL;

require_once __DIR__ . '/vendor/autoload.php';

final class RichText {
    private const HTML_LIMIT = 2 * 1024 * 1024;
    private const OUTPUT_LIMIT = 16 * 1024 * 1024;
    private const VALUE_LIMIT = 64 * 1024;
    private const NODE_LIMIT = 100000;
    private const DEPTH_LIMIT = 128;
    private const SPACE = '[\x09-\x0d \x{a0}\x{1680}\x{2000}-\x{200a}\x{2028}\x{2029}\x{202f}\x{205f}\x{3000}\x{feff}]';
    private const INLINE = ['br', 'b', 'strong', 'i', 'em', 's', 'strike', 'del', 'u', 'a'];
    private const BLOCK = ['p', 'div', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'li', 'blockquote', 'figure', 'figcaption'];
    private const MEDIA = ['img', 'video', 'source'];
    private const DROP = ['script', 'style', 'iframe', 'template', 'head', 'title', 'noembed', 'noframes',
        'noscript', 'plaintext', 'xmp', 'audio', 'colgroup', 'thead'];
    private const ATTRIBUTES = [
        'a' => ['href', 'title'], 'img' => ['src', 'alt', 'width', 'height', 'loading'],
        'video' => ['src', 'poster', 'controls', 'playsinline', 'preload', 'width', 'height'], 'source' => ['src', 'type'],
    ];

    private int $nodes = 0;
    private string $error;

    private function __construct(string $error) {
        $this->error = $error;
    }

    public static function trim(string $value): string {
        return preg_replace('/\A' . self::SPACE . '+|' . self::SPACE . '+\z/u', '', $value) ?? $value;
    }

    private function fail(): never {
        throw new ApiError(422, $this->error);
    }

    private function parse(string $html): DOMElement {
        if (strlen($html) > self::HTML_LIMIT || !preg_match('//u', $html) || str_contains($html, "\0")) $this->fail();
        $doc = new DOMDocument('1.0', 'UTF-8');
        $config = new Config();
        $config->htmlNamespace = true;
        $context = $doc->createElementNS(Parser::HTML_NAMESPACE, 'div');
        $data = new Data($html, 'UTF-8', null, $config);
        $stack = new OpenElementsStack(Parser::HTML_NAMESPACE, $context);
        $modes = new TemplateInsertionModesStack();
        $tokenizer = new Tokenizer($data, $stack, null);
        // Check the parser's live stacks before handing each token to the tree builder.
        $tree = new class($doc, $data, $tokenizer, $tokenizer->tokenize(), null, $stack, $modes,
            $context, Parser::NO_QUIRKS_MODE, $config) extends TreeConstructor {
            public function constructBounded(int $limit, int $depth, Closure $fail): void {
                $tokens = $this->tokenList;
                $this->tokenList = (function () use ($tokens, $limit, $depth, $fail): Generator {
                    $count = 0;
                    foreach ($tokens as $token) {
                        if (++$count > $limit || count($this->stack) > $depth
                            || count($this->activeFormattingElementsList) > $depth
                            || count($this->templateInsertionModes) > $depth) $fail();
                        yield $token;
                    }
                })();
                try {
                    $this->constructTree();
                } finally {
                    $this->tokenList = $tokens;
                }
            }
        };
        $tree->constructBounded(self::NODE_LIMIT, self::DEPTH_LIMIT, $this->fail(...));
        $this->nodes = 0;
        $this->countTree($doc->documentElement);
        return $doc->documentElement;
    }

    private function countTree(DOMNode $node, int $depth = 0): void {
        if (++$this->nodes > self::NODE_LIMIT || $depth > self::DEPTH_LIMIT) $this->fail();
        foreach ($node->childNodes as $child) $this->countTree($child, $depth + 1);
    }

    private function element(DOMDocument $doc, string $tag): DOMElement {
        if (++$this->nodes > self::NODE_LIMIT) $this->fail();
        return $doc->createElement($tag);
    }

    private static function localMedia(string $url): bool {
        return preg_match('~\A(?:assets|media)/[A-Za-z0-9][A-Za-z0-9._/-]*\z~', $url) === 1
            && !preg_match('~(?:\A|/)\.{1,2}(?:/|\z)~', $url);
    }

    private static function safeHref(string $url): bool {
        if ($url === '' || preg_match('/[\x00-\x20\x7f]|\\\\/', $url)) return false;
        $path = substr($url, 0, strcspn($url, '?#'));
        if (preg_match('~\Ahttps?://~i', $url)) {
            try {
                return (new URL($url, 'https://local.invalid/'))->hostname !== '';
            } catch (\Rowbot\URL\Exception\TypeError) {
                return false;
            }
        }
        if (preg_match('/\A(?:mailto|tel):/i', $url)) {
            return strpos($url, ':') < strlen($url) - 1 && URL::canParse($url, 'https://local.invalid/');
        }
        if (str_starts_with($url, '//') || str_contains($path, ':') || preg_match('/%(?![0-9a-f]{2})/i', $path)) return false;
        $decoded = rawurldecode($path);
        return preg_match('//u', $decoded) === 1 && !preg_match('~(?:\A|/)\.{1,2}(?:/|\z)~', $decoded)
            && URL::canParse($url, 'https://local.invalid/');
    }

    private static function validAttribute(string $name, string $value): bool {
        return match ($name) {
            'href' => self::safeHref($value),
            'src', 'poster' => self::localMedia($value),
            'height', 'width' => preg_match('/\A[1-9][0-9]*\z/', $value) === 1,
            'preload' => in_array($value, ['none', 'metadata', 'auto'], true),
            'loading' => in_array($value, ['lazy', 'eager'], true),
            'type' => in_array($value, ['video/mp4', 'video/webm', 'video/quicktime', 'video/ogg'], true),
            default => true,
        };
    }

    private function clean(DOMNode $target, DOMNode $source, bool $short): void {
        $doc = $target->ownerDocument;
        foreach ($source->childNodes as $node) {
            if ($node instanceof DOMText) {
                if (++$this->nodes > self::NODE_LIMIT) $this->fail();
                $target->appendChild($doc->createTextNode($node->data));
            } elseif ($node instanceof DOMElement && $node->namespaceURI === Parser::HTML_NAMESPACE
                && !in_array($tag = $node->localName, self::DROP, true)) {
                if ((!in_array($tag, self::BLOCK, true) && !in_array($tag, self::INLINE, true)
                    && !in_array($tag, self::MEDIA, true)) || ($tag === 'div' && !$short)) {
                    $this->clean($target, $node, $short);
                    continue;
                }
                $copy = $this->element($doc, match ($tag) { 'h1' => 'h2', 'b' => 'strong', default => $tag });
                foreach ($node->attributes as $attribute) {
                    if ($attribute->namespaceURI !== null || $attribute->prefix !== '') continue;
                    $name = $attribute->localName;
                    if (strlen($name) > self::VALUE_LIMIT || strlen($attribute->value) > self::VALUE_LIMIT) $this->fail();
                    if (in_array($name, self::ATTRIBUTES[$tag] ?? [], true)) {
                        $value = self::trim($attribute->value);
                        if (self::validAttribute($name, $value)) $copy->setAttribute($name, $value);
                    }
                }
                $target->appendChild($copy);
                $this->clean($copy, $node, $short);
            }
        }
    }

    private static function children(DOMNode $node): Generator {
        for ($child = $node->firstChild; $child; $child = $next) {
            $next = $child->nextSibling;
            yield $child;
        }
    }

    private static function nearestFigure(DOMNode $node): ?DOMNode {
        for ($parent = $node->parentNode; $parent; $parent = $parent->parentNode) {
            if ($parent->nodeName === 'figure') return $parent;
        }
        return null;
    }

    private static function contains(DOMNode $node, array $tags): bool {
        foreach ($node->childNodes as $child) {
            if (in_array($child->nodeName, $tags, true) || self::contains($child, $tags)) return true;
        }
        return false;
    }

    private static function hasText(DOMNode $node): bool {
        if ($node instanceof DOMText) return self::trim($node->data) !== '';
        foreach ($node->childNodes as $child) if (self::hasText($child)) return true;
        return false;
    }

    private function normalizeMedia(DOMNode $root): void {
        foreach (self::children($root) as $node) {
            $tag = $node->nodeName;
            if ($tag === 'img' || $tag === 'video') {
                if ($tag === 'img' && !$node->hasAttribute('src')) {
                    $root->removeChild($node);
                    continue;
                }
                if (!self::nearestFigure($node)) {
                    $figure = $this->element($root->ownerDocument, 'figure');
                    $root->insertBefore($figure, $node);
                    $figure->appendChild($node);
                }
                if ($tag === 'img') {
                    if (!$node->hasAttribute('alt')) $node->setAttribute('alt', '');
                    if (!$node->hasAttribute('loading')) $node->setAttribute('loading', 'lazy');
                } else {
                    $node->setAttribute('controls', '');
                    $node->setAttribute('playsinline', '');
                    if (!$node->hasAttribute('preload')) $node->setAttribute('preload', 'metadata');
                }
            } elseif ($tag === 'source' && ($root->nodeName !== 'video' || !$node->hasAttribute('src'))) {
                $root->removeChild($node);
                continue;
            }
            $this->normalizeMedia($node);
        }
    }

    private static function liftMedia(DOMNode $root, DOMNode $figure, DOMNode $before): void {
        foreach (self::children($root) as $node) {
            if (in_array($node->nodeName, ['img', 'video'], true) && self::nearestFigure($node) === $figure) {
                $figure->insertBefore($node, $before);
            } else self::liftMedia($node, $figure, $before);
        }
    }

    private function normalizeFigures(DOMNode $root): void {
        foreach ($root->childNodes as $child) $this->normalizeFigures($child);
        if ($root->nodeName !== 'figure') return;
        $root->setAttribute('class', 'stack');
        $caption = $this->element($root->ownerDocument, 'figcaption');
        foreach (self::children($root) as $child) {
            if ($child instanceof DOMElement) {
                if (in_array($child->nodeName, ['img', 'video', 'figure'], true)) continue;
                if (self::contains($child, ['img', 'video', 'figure'])) {
                    if (!self::hasText($child)) continue;
                    self::liftMedia($child, $root, $child);
                }
                if ($child->nodeName === 'figcaption') {
                    foreach (self::children($child) as $node) $caption->appendChild($node);
                    $root->removeChild($child);
                    continue;
                }
            }
            $caption->appendChild($child);
        }
        if (self::hasText($caption)) $root->appendChild($caption);
    }

    private function wrapParagraphs(DOMElement $root): void {
        $paragraph = null;
        foreach (self::children($root) as $node) {
            if ($node instanceof DOMText || (in_array($node->nodeName, self::INLINE, true) && !self::contains($node, self::BLOCK))) {
                if (!$paragraph) {
                    if ($node instanceof DOMText && !self::hasText($node)) continue;
                    $paragraph = $this->element($root->ownerDocument, 'p');
                    $root->insertBefore($paragraph, $node);
                }
                $paragraph->appendChild($node);
            } else $paragraph = null;
        }
    }

    private static function removeMedia(DOMNode $root): void {
        foreach (self::children($root) as $node) {
            if (in_array($node->nodeName, self::MEDIA, true)) $root->removeChild($node);
            else self::removeMedia($node);
        }
    }

    private function flush(DOMElement $target, DOMElement &$paragraph): void {
        if (self::hasText($paragraph) || self::contains($paragraph, ['br'])) $target->appendChild($paragraph);
        $paragraph = $this->element($target->ownerDocument, 'p');
    }

    private function shortParagraphs(DOMNode $root, DOMElement $target, DOMElement &$paragraph): void {
        foreach (self::children($root) as $node) {
            if ($node instanceof DOMText) $paragraph->appendChild($node);
            elseif (!in_array($node->nodeName, self::MEDIA, true)) {
                if (in_array($node->nodeName, self::INLINE, true) && !self::contains($node, self::BLOCK)) {
                    self::removeMedia($node);
                    $paragraph->appendChild($node);
                } else {
                    $this->flush($target, $paragraph);
                    $this->shortParagraphs($node, $target, $paragraph);
                    $this->flush($target, $paragraph);
                }
            }
        }
    }

    private function serialize(DOMNode $root): string {
        $this->nodes = 0;
        $this->countTree($root);
        $html = '';
        $escape = ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;', "\u{a0}" => '&nbsp;'];
        $append = function (string $value) use (&$html): void {
            if (strlen($html) + strlen($value) > self::OUTPUT_LIMIT) $this->fail();
            $html .= $value;
        };
        $visit = static function (DOMNode $parent) use (&$visit, $append, $escape): void {
            foreach ($parent->childNodes as $node) {
                if ($node instanceof DOMText) {
                    $append(strtr($node->data, $escape));
                } elseif ($node instanceof DOMElement) {
                    $tag = $node->localName;
                    $append("<$tag");
                    foreach ($node->attributes as $attribute) {
                        $append(' ' . $attribute->localName . '="' . strtr($attribute->value, $escape + ['"' => '&quot;']) . '"');
                    }
                    $append('>');
                    if (!in_array($tag, ['br', 'img', 'source'], true)) {
                        $visit($node);
                        $append("</$tag>");
                    }
                }
            }
        };
        $visit($root);
        return $html;
    }

    public static function sanitize(string $html, bool $short = false): string {
        if ($html === '') return '';
        $work = new self('Cannot sanitize rich text.');
        $parsed = $work->parse($html);
        $doc = new DOMDocument('1.0', 'UTF-8');
        $clean = $work->element($doc, 'div');
        $work->clean($clean, $parsed, $short);
        $work->normalizeMedia($clean);
        $work->normalizeFigures($clean);
        if ($short) {
            $target = $work->element($doc, 'div');
            $paragraph = $work->element($doc, 'p');
            $work->shortParagraphs($clean, $target, $paragraph);
            $work->flush($target, $paragraph);
            $clean = $target;
        } else $work->wrapParagraphs($clean);
        return $work->serialize($clean);
    }

    public static function render(string $html, string $home): string {
        if ($html === '') return '';
        $work = new self('Cannot prepare rich text.');
        $parsed = $work->parse($html);
        $children = array_values(array_filter(iterator_to_array($parsed->childNodes),
            static fn(DOMNode $node): bool => !$node instanceof DOMText || self::hasText($node)));
        if (count($children) === 1 && $children[0]->nodeName === 'p') {
            $blank = true;
            foreach ($children[0]->childNodes as $child) {
                if (!(($child instanceof DOMText && !self::hasText($child))
                    || ($child->nodeName === 'br' && !$child->hasChildNodes()))) $blank = false;
            }
            if ($blank) return '';
        }
        $changed = false;
        foreach ($parsed->getElementsByTagNameNS(Parser::HTML_NAMESPACE, 'a') as $link) {
            $href = $link->getAttribute('href');
            $length = strcspn($href, '?#');
            if (in_array(substr($href, 0, $length), ['/', 'index.html', './index.html'], true)) {
                $value = $home . substr($href, $length);
                if (strlen($value) > self::VALUE_LIMIT) $work->fail();
                if ($value !== $href) {
                    $link->setAttribute('href', $value);
                    $changed = true;
                }
            }
        }
        return $changed ? $work->serialize($parsed) : $html;
    }

    public static function mediaPaths(string $html, array &$paths): void {
        if ($html === '') return;
        $work = new self('Cannot collect referenced media.');
        $root = $work->parse($html);
        $visit = static function (DOMNode $parent) use (&$visit, &$paths, $work): void {
            foreach ($parent->childNodes as $child) {
                if ($child instanceof DOMElement && $child->namespaceURI === Parser::HTML_NAMESPACE
                    && in_array($child->localName, self::MEDIA, true)) {
                    foreach ($child->localName === 'video' ? ['src', 'poster'] : ['src'] as $name) {
                        $path = $child->getAttribute($name);
                        if (self::localMedia($path)) $paths[$path] = true;
                        if (count($paths) > self::NODE_LIMIT) $work->fail();
                    }
                }
                $visit($child);
            }
        };
        $visit($root);
    }

    public static function headingId(string $text, array &$used): string {
        $error = 'Cannot generate section heading ID.';
        if (strlen($text) > self::HTML_LIMIT || count($used) >= self::NODE_LIMIT) throw new ApiError(422, $error);
        $normalized = Normalizer::normalize($text, Normalizer::FORM_KD);
        if ($normalized === false || strlen($normalized) > self::OUTPUT_LIMIT) throw new ApiError(422, $error);
        $withoutMarks = preg_replace('/[\x{300}-\x{36f}]/u', '', $normalized);
        $slug = trim(preg_replace('/[^a-z0-9]+/', '-', mb_strtolower($withoutMarks, 'UTF-8')), '-');
        $base = $slug === '' ? 'label' : rtrim(substr($slug, 0, 25), '-');
        $id = $base;
        for ($count = 1; isset($used[$id]); $count++) {
            $suffix = "-$count";
            $id = rtrim(substr($base, 0, 25 - strlen($suffix)), '-') . $suffix;
        }
        $used[$id] = true;
        return $id;
    }
}
