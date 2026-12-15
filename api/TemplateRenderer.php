<?php
declare(strict_types=1);

final class TemplateRenderer {
    private const MAX_OUTPUT = 16 * 1024 * 1024;
    private const MAX_TOTAL = 64 * 1024 * 1024;
    private const MAX_DEPTH = 256;
    private int $steps = 0;
    private int $bytes = 0;
    private int $outputLength = 0;
    private array $dependencies = [];

    public function __construct(private readonly object $partials, private readonly array $rawSlots) {}

    public function files(array $documents): array {
        $files = [];
        foreach ($documents as $document) {
            $files[] = (object)['path' => $document->path, 'html' => $this->document($document)];
        }
        return $files;
    }

    public function document(object $document, bool $validateOnly = false): string {
        $values = new stdClass();
        foreach ($document->values as $key => $value) $values->$key = $this->expand($value, 1);
        return $this->render($document->template, $values, $validateOnly);
    }

    public function dependencies(): array {
        return $this->dependencies;
    }

    private function expand(mixed $value, int $depth): mixed {
        if (!is_array($value) && !is_object($value)) return $value;
        if ($depth > 64) throw new ApiError(422, 'Template composition is too deep.');
        $expanded = [];
        foreach ($value as $key => $child) $expanded[$key] = $this->expand($child, $depth + 1);
        if (is_array($value)) return $expanded;
        return isset($expanded['$render']) ? $this->render($expanded['$render'], $expanded['values']) : (object)$expanded;
    }

    private function render(string $template, object $values, bool $validateOnly = false): string {
        $this->outputLength = 0;
        $html = $validateOnly ? null : '';
        $this->emit($template, [$values], $html);
        return $html ?? '';
    }

    private function append(?string &$html, string $text): void {
        $length = strlen($text);
        if (($this->outputLength += $length) > self::MAX_OUTPUT) throw new ApiError(422, 'Rendered document is too large.');
        if (($this->bytes += $length) > self::MAX_TOTAL) throw new ApiError(422, 'Rendered website is too large.');
        if ($html !== null) $html .= $text;
    }

    private function emit(string $template, array $scopes, ?string &$html, string $indent = '', int $nesting = 0): void {
        $source = $this->partials->$template ?? null;
        if (!is_string($source)) throw new ApiError(422, "Template is missing: $template");
        $this->dependencies[$template] ??= hash('sha256', $source);
        $open = '{{';
        $close = '}}';
        $enabled = true;
        $state = 1;
        $cursor = 0;
        $frames = [];
        $prefix = $indent;
        $pending = '';
        $whitespace = " \t\r\n\v\f";
        $invalid = static function (int $code) use ($template): never {
            throw new ApiError(422, "Invalid template $template (Mustach error $code).");
        };
        while (true) {
            if (++$this->steps > 2000000) throw new ApiError(422, 'Template expansion is too large.');
            $start = $cursor;
            while (true) {
                $ordinary = strcspn($source, $open[0] . $whitespace, $start);
                if ($ordinary) {
                    if ($state === 2 && $enabled) {
                        $this->append($html, $prefix . $pending);
                        $prefix = $pending = '';
                    }
                    $state = 0;
                    $start += $ordinary;
                }
                $char = $source[$start] ?? '';
                if ($char === '' || $char === "\n" || $char === "\r") {
                    if ($char === "\r" && ($source[$start + 1] ?? '') === "\n") $start++;
                    $end = $start + (int)($char !== '');
                    if ($state !== 2 && $enabled) {
                        if ($start !== $cursor) $this->append($html, $prefix . $pending);
                        $this->append($html, substr($source, $cursor, $end - $cursor));
                    }
                    if ($char === '') {
                        if ($frames !== []) $invalid(-2);
                        return;
                    }
                    $cursor = $start = $end;
                    $state = 1;
                    $prefix = $indent;
                    $pending = '';
                    continue;
                }
                if ($char === $open[0] && substr_compare($source, $open, $start, strlen($open)) === 0) break;
                if (!str_contains($whitespace, $char)) {
                    if ($state === 2 && $enabled) {
                        $this->append($html, $prefix . $pending);
                        $prefix = $pending = '';
                    }
                    $state = 0;
                }
                $start++;
            }
            if ($state === 2 && $enabled) {
                $this->append($html, $prefix . $pending);
                $prefix = $pending = '';
                $state = 0;
            }
            $before = $enabled ? substr($source, $cursor, $start - $cursor) : '';
            $begin = $start + strlen($open);
            $end = strpos($source, $close, $begin);
            if ($end === false) $invalid(-2);
            $kind = $source[$begin];
            $cursor = $end + strlen($close);
            if ($kind === '{') {
                if (trim($close, '}') === '') {
                    if (($source[$cursor] ?? '') !== '}') $invalid(-8);
                    $cursor++;
                } else {
                    if ($end === $begin || $source[$end - 1] !== '}') $invalid(-8);
                    $end--;
                }
            }
            $argument = substr($source, $begin + (int)str_contains('!#^/>&={', $kind),
                $end - $begin - (int)str_contains('!#^/>&={', $kind));
            $name = trim($argument, $whitespace);
            if (!str_contains('!#^/>=', $kind)) $state = 0;
            if ($state) {
                $state = 2;
                $pending = $before;
            } elseif ($enabled) {
                $this->append($html, $prefix);
                $this->append($html, $before);
                $prefix = $pending = $before = '';
            }
            if ($kind === '!') continue;
            if ($kind === '=') {
                if (!str_ends_with($argument, '=') ||
                    !preg_match('/\A(\S{1,8})\s+(\S[\s\S]{0,7})\z/', trim(substr($argument, 0, -1), $whitespace), $match)) {
                    $invalid(-5);
                }
                [, $open, $close] = $match;
                continue;
            }
            if ($name === '') $invalid(-3);
            if (strlen($name) > 4096) $invalid(-4);
            if ($kind === '#' || $kind === '^') {
                if (count($frames) >= self::MAX_DEPTH) $invalid(-6);
                $items = [];
                if ($enabled) {
                    [, $value] = $this->lookup($scopes, $name);
                    if ($value !== null && $value !== false && $value !== '' && $value !== []) {
                        if (count($scopes) > self::MAX_DEPTH) throw new ApiError(422, 'Template context is too deep.');
                        $items = is_array($value) ? $value : [$value];
                        $scopes[] = $items[0];
                    }
                }
                $frames[] = [$name, $cursor, $enabled, $items, 0];
                $enabled = $enabled && (($kind === '#') === ($items !== []));
                continue;
            }
            if ($kind === '/') {
                $index = count($frames) - 1;
                $frame = $frames[$index] ?? null;
                if ($frame === null || $frame[0] !== $name) $invalid(-7);
                if ($enabled && array_key_exists($next = $frame[4] + 1, $frame[3])) {
                    $scopes[count($scopes) - 1] = $frame[3][$next];
                    $frames[$index][4] = $next;
                    $cursor = $frame[1];
                } else {
                    array_pop($frames);
                    $enabled = $frame[2];
                    if ($frame[3] !== []) array_pop($scopes);
                }
                continue;
            }
            if (!$enabled) continue;
            if ($kind === '>') {
                if ($nesting >= 32) throw new ApiError(422, 'Invalid template: partial nesting is too deep.');
                $this->emit($name, $scopes, $html, $prefix . $before, $nesting + 1);
                continue;
            }
            $raw = $kind === '&' || $kind === '{';
            if ($raw && !in_array($name, $this->rawSlots, true)) throw new ApiError(422, "Unsupported raw slot: $name");
            [$found, $value] = $this->lookup($scopes, $name);
            if (!$found) throw new ApiError(422, "Missing string field: $name");
            if ($value === null) continue;
            if (!is_scalar($value)) throw new ApiError(422, "Expected a scalar field: $name");
            $text = match (true) {
                is_bool($value) => $value ? 'true' : 'false',
                is_float($value) || is_int($value) => sprintf('%.17g', $value),
                default => $value,
            };
            $this->append($html, $raw ? $text : strtr($text, [
                '&' => '&amp;', '<' => '&lt;', '>' => '&gt;', '"' => '&quot;', "'" => '&#39;',
            ]));
        }
    }

    private function lookup(array $scopes, string $name): array {
        if ($name === '.') return [true, $scopes[count($scopes) - 1]];
        $path = explode('.', $name);
        $first = array_shift($path);
        for ($i = count($scopes) - 1; $i >= 0; $i--) {
            if (!is_object($scopes[$i]) || !property_exists($scopes[$i], $first)) continue;
            $value = $scopes[$i]->$first;
            foreach ($path as $key) {
                if (!is_object($value) || !property_exists($value, $key)) return [false, null];
                $value = $value->$key;
            }
            return [true, $value];
        }
        return [false, null];
    }
}
