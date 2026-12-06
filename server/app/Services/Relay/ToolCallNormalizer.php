<?php

namespace App\Services\Relay;

use Illuminate\Support\Str;

/**
 * 兼容部分模型（尤其是 Qwen3-VL）没有按 OpenAI 规范返回 tool_calls 的情况。
 *
 * 这些模型会把工具调用写进 reasoning_content：
 * <tool_call>{"name":"write_file","arguments":{"path":"hello.txt","content":"..."}}</tool_call>
 * 有时还会把参数包成 {"raw":"..."}，或者用 Python 风格的字符串重复表达式。
 */
class ToolCallNormalizer
{
    public static function normalizeResponse(array $body): array
    {
        foreach ($body['choices'] ?? [] as $index => $choice) {
            if (! is_array($choice) || ! is_array($choice['message'] ?? null)) {
                continue;
            }

            $message = $choice['message'];
            $calls = self::normalizeCalls($message['tool_calls'] ?? []);

            if ($calls === []) {
                $calls = self::extractLegacyCalls($message);
            }

            if ($calls === []) {
                continue;
            }

            $message['tool_calls'] = $calls;
            if (isset($message['content'])) {
                $message['content'] = self::stripToolCallTags((string) $message['content']);
            }
            if (isset($message['reasoning_content'])) {
                $message['reasoning_content'] = self::stripToolCallTags((string) $message['reasoning_content']);
            }

            $body['choices'][$index]['message'] = $message;
            $body['choices'][$index]['finish_reason'] = 'tool_calls';
        }

        // Qwen3-VL 还有另一种异常：最终回答写进 reasoning_content，
        // content 为空。没有工具调用时把可读答案提升到 content，避免空白气泡。
        foreach ($body['choices'] ?? [] as $index => $choice) {
            if (! is_array($choice) || ! is_array($choice['message'] ?? null)) {
                continue;
            }

            $message = $choice['message'];
            $content = trim((string) ($message['content'] ?? ''));
            $reasoning = trim((string) ($message['reasoning_content'] ?? ''));
            $hasCalls = is_array($message['tool_calls'] ?? null) && $message['tool_calls'] !== [];

            if (! $hasCalls && $content === '' && $reasoning !== '' && ! str_contains($reasoning, '<tool_call>')) {
                $message['content'] = $reasoning;
                $message['reasoning_content'] = '';
                $body['choices'][$index]['message'] = $message;
            }
        }

        return $body;
    }

    /**
     * @param  mixed  $calls
     * @return array<int, array<string, mixed>>
     */
    private static function normalizeCalls(mixed $calls): array
    {
        if (! is_array($calls)) {
            return [];
        }

        $normalized = [];

        foreach ($calls as $call) {
            if (! is_array($call)) {
                continue;
            }

            $function = is_array($call['function'] ?? null) ? $call['function'] : [];
            $name = trim((string) ($function['name'] ?? $call['name'] ?? ''));
            if ($name === '') {
                continue;
            }

            $rawArguments = $function['arguments'] ?? $call['arguments'] ?? [];
            $arguments = is_array($rawArguments)
                ? $rawArguments
                : self::decodeArguments((string) $rawArguments, $name);

            $normalized[] = [
                'id' => (string) ($call['id'] ?? '') !== ''
                    ? (string) $call['id']
                    : 'call_'.Str::lower(Str::random(12)),
                'type' => 'function',
                'function' => [
                    'name' => $name,
                    'arguments' => json_encode($arguments, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ],
            ];
        }

        return $normalized;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private static function extractLegacyCalls(array $message): array
    {
        $texts = [];

        foreach (['reasoning_content', 'content'] as $key) {
            if (isset($message[$key]) && is_string($message[$key]) && str_contains($message[$key], '<tool_call>')) {
                $texts[] = $message[$key];
            }
        }

        $calls = [];

        foreach ($texts as $text) {
            if (preg_match_all('/<tool_call>\s*(.*?)\s*<\/tool_call>/is', $text, $matches)) {
                foreach ($matches[1] as $block) {
                    $call = self::parseLegacyBlock($block);
                    if ($call !== null) {
                        $calls[] = $call;
                    }
                }
            } else {
                // 输出被 max_tokens 截断时可能没有闭合标签；只要参数对象
                // 已经完整，仍然可以安全执行。
                $position = stripos($text, '<tool_call>');
                if ($position !== false) {
                    $rest = ltrim(substr($text, $position + strlen('<tool_call>')));
                    if (str_starts_with($rest, '{')) {
                        $object = self::extractBalancedObject($rest);
                        if ($object !== null) {
                            $call = self::parseLegacyBlock($object);
                            if ($call !== null) {
                                $calls[] = $call;
                            }
                        }
                    }
                }
            }

            if ($calls !== []) {
                break;
            }
        }

        return $calls;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function parseLegacyBlock(string $block): ?array
    {
        $block = trim($block);
        if ($block === '') {
            return null;
        }

        $name = '';
        if (preg_match('/"name"\s*:\s*("(?:\\\\.|[^"\\\\])*")/u', $block, $match)) {
            $decodedName = json_decode($match[1], true);
            $name = is_string($decodedName) ? $decodedName : '';
        }
        if ($name === '') {
            return null;
        }

        $arguments = [];
        if (preg_match('/"arguments"\s*:\s*/u', $block, $match, PREG_OFFSET_CAPTURE)) {
            $offset = $match[0][1] + strlen($match[0][0]);
            $rest = ltrim(substr($block, $offset));

            if (str_starts_with($rest, '{')) {
                $object = self::extractBalancedObject($rest);
                if ($object !== null) {
                    $arguments = self::decodeArguments($object, $name);
                }
            } elseif (str_starts_with($rest, '"')) {
                $string = self::extractQuotedString($rest);
                if ($string !== null) {
                    $inner = json_decode($string, true);
                    if (is_string($inner)) {
                        $arguments = self::decodeArguments($inner, $name);
                    }
                }
            }
        }

        return [
            'id' => 'call_'.Str::lower(Str::random(12)),
            'type' => 'function',
            'function' => [
                'name' => $name,
                'arguments' => json_encode($arguments, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ],
        ];
    }

    public static function decodeArguments(string $raw, string $tool = ''): array
    {
        $raw = trim($raw);
        if ($raw === '') {
            return [];
        }

        $raw = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', $raw) ?? $raw;
        $decoded = json_decode($raw, true);

        if (is_array($decoded)) {
            return self::unwrapArguments($decoded, $tool);
        }

        if (is_string($decoded) && trim($decoded) !== '') {
            $nested = json_decode($decoded, true);
            if (is_array($nested)) {
                return self::unwrapArguments($nested, $tool);
            }
        }

        // 参数本身被多包了一层字符串，例如 "{\"path\":\"hello.txt\"}"。
        if (str_starts_with($raw, '"') && str_ends_with($raw, '"')) {
            $inner = json_decode($raw, true);
            if (is_string($inner) && trim($inner) !== '') {
                return self::decodeArguments($inner, $tool);
            }
        }

        return self::decodeLooseArguments($raw, $tool);
    }

    private static function unwrapArguments(array $arguments, string $tool): array
    {
        if (isset($arguments['arguments']) && (is_array($arguments['arguments']) || is_string($arguments['arguments']))) {
            $nested = is_array($arguments['arguments'])
                ? $arguments['arguments']
                : self::decodeArguments((string) $arguments['arguments'], $tool);
            if ($nested !== []) {
                return $nested;
            }
        }

        if (isset($arguments['raw']) && is_string($arguments['raw']) && count($arguments) === 1) {
            $nested = self::decodeArguments($arguments['raw'], $tool);
            if ($nested !== []) {
                return $nested;
            }
        }

        if ($tool === 'write_file'
            && isset($arguments['content'])
            && is_string($arguments['content'])
            && self::looksLikeStringExpression($arguments['content'])) {
            $evaluated = self::evaluateStringExpression($arguments['content']);
            if ($evaluated !== null) {
                $arguments['content'] = $evaluated;
            }
        }

        return $arguments;
    }

    private static function decodeLooseArguments(string $raw, string $tool): array
    {
        $arguments = [];

        foreach (['path', 'from', 'to', 'query', 'city', 'timezone', 'max_chars', 'depth'] as $key) {
            $value = self::stringField($raw, $key);
            if ($value !== null) {
                $arguments[$key] = $value;
            }
        }

        if ($tool === 'write_file' && preg_match('/"content"\s*:\s*(.+?)(?=,\s*"(?:path|create_dirs|overwrite|recursive|from|to)"\s*:|\}\s*$)/su', $raw, $match)) {
            $expression = trim($match[1]);
            $content = null;

            if (str_starts_with($expression, '"') || str_starts_with($expression, "'")) {
                $content = self::evaluateStringExpression($expression);
            } else {
                $decoded = json_decode($expression, true);
                if (is_string($decoded)) {
                    $content = $decoded;
                }
            }

            if ($content !== null) {
                $arguments['content'] = $content;
            }
        }

        foreach (['create_dirs', 'overwrite', 'recursive'] as $key) {
            if (preg_match('/"'.preg_quote($key, '/').'"\s*:\s*(true|false)/i', $raw, $match)) {
                $arguments[$key] = strtolower($match[1]) === 'true';
            }
        }

        if ($arguments === [] && str_contains($raw, '"raw"')) {
            $rawValue = self::stringField($raw, 'raw');
            if ($rawValue !== null) {
                return self::decodeArguments($rawValue, $tool);
            }
        }

        return $arguments;
    }

    private static function stringField(string $raw, string $key): ?string
    {
        if (! preg_match('/"'.preg_quote($key, '/').'"\s*:\s*("(?:\\\\.|[^"\\\\])*")/u', $raw, $match)) {
            return null;
        }

        $value = json_decode($match[1], true);

        return is_string($value) ? $value : null;
    }

    private static function extractBalancedObject(string $text): ?string
    {
        $length = strlen($text);
        $depth = 0;
        $inString = false;
        $escaped = false;

        for ($i = 0; $i < $length; $i++) {
            $char = $text[$i];

            if ($inString) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($char === '\\') {
                    $escaped = true;
                } elseif ($char === '"') {
                    $inString = false;
                }

                continue;
            }

            if ($char === '"') {
                $inString = true;
                continue;
            }
            if ($char === '{') {
                $depth++;
                continue;
            }
            if ($char === '}') {
                $depth--;
                if ($depth === 0) {
                    return substr($text, 0, $i + 1);
                }
            }
        }

        return null;
    }

    private static function extractQuotedString(string $text): ?string
    {
        $length = strlen($text);
        $escaped = false;

        for ($i = 1; $i < $length; $i++) {
            $char = $text[$i];
            if ($escaped) {
                $escaped = false;
                continue;
            }
            if ($char === '\\') {
                $escaped = true;
                continue;
            }
            if ($char === '"') {
                return substr($text, 0, $i + 1);
            }
        }

        return null;
    }

    private static function stripToolCallTags(string $text): string
    {
        $text = preg_replace('/<tool_call>.*?<\/tool_call>/is', '', $text) ?? $text;

        return trim($text);
    }

    private static function looksLikeStringExpression(string $value): bool
    {
        return preg_match('/^\s*["\']/', $value) === 1 && preg_match('/[*+]/', $value) === 1;
    }

    /**
     * 只解析字符串字面量、括号、+ 和 * 整数，不执行任意 PHP/JS。
     */
    public static function evaluateStringExpression(string $expression): ?string
    {
        $index = 0;
        $value = self::parseExpression($expression, $index);

        if ($value === null) {
            return null;
        }

        self::skipWhitespace($expression, $index);
        if ($index !== strlen($expression)) {
            return null;
        }

        return strlen($value) <= 200000 ? $value : null;
    }

    private static function parseExpression(string $expression, int &$index): ?string
    {
        $left = self::parseTerm($expression, $index);
        if ($left === null) {
            return null;
        }

        while (true) {
            self::skipWhitespace($expression, $index);
            if (($expression[$index] ?? '') !== '+') {
                break;
            }

            $index++;
            $right = self::parseTerm($expression, $index);
            if ($right === null) {
                return null;
            }
            $left .= $right;
            if (strlen($left) > 200000) {
                return null;
            }
        }

        return $left;
    }

    private static function parseTerm(string $expression, int &$index): ?string
    {
        $left = self::parsePrimary($expression, $index);
        if ($left === null) {
            return null;
        }

        while (true) {
            self::skipWhitespace($expression, $index);
            if (($expression[$index] ?? '') !== '*') {
                break;
            }

            $index++;
            self::skipWhitespace($expression, $index);
            if (! preg_match('/\G(\d{1,6})/', $expression, $match, 0, $index)) {
                return null;
            }
            $index += strlen($match[1]);
            $times = (int) $match[1];
            if ($times < 0 || strlen($left) * $times > 200000) {
                return null;
            }
            $left = str_repeat($left, $times);
        }

        return $left;
    }

    private static function parsePrimary(string $expression, int &$index): ?string
    {
        self::skipWhitespace($expression, $index);
        $char = $expression[$index] ?? '';

        if ($char === '(') {
            $index++;
            $value = self::parseExpression($expression, $index);
            self::skipWhitespace($expression, $index);

            if ($value === null || ($expression[$index] ?? '') !== ')') {
                return null;
            }
            $index++;

            return $value;
        }

        if ($char === '"' || $char === "'") {
            return self::parseStringLiteral($expression, $index, $char);
        }

        return null;
    }

    private static function parseStringLiteral(string $expression, int &$index, string $quote): ?string
    {
        $length = strlen($expression);
        $value = '';
        $index++;

        while ($index < $length) {
            $char = $expression[$index++];

            if ($char === $quote) {
                return $value;
            }

            if ($char !== '\\') {
                $value .= $char;
                continue;
            }

            if ($index >= $length) {
                return null;
            }

            $escaped = $expression[$index++];
            $value .= match ($escaped) {
                'n' => "\n",
                'r' => "\r",
                't' => "\t",
                'b' => "\x08",
                'f' => "\f",
                'v' => "\v",
                '\\' => '\\',
                '"' => '"',
                "'" => "'",
                '/' => '/',
                'u' => self::parseUnicodeEscape($expression, $index) ?? '',
                default => $escaped,
            };
        }

        return null;
    }

    private static function parseUnicodeEscape(string $expression, int &$index): ?string
    {
        if (! preg_match('/\G[0-9a-fA-F]{4}/', $expression, $match, 0, $index)) {
            return null;
        }

        $index += 4;
        $code = hexdec($match[0]);

        return mb_chr($code, 'UTF-8') ?: null;
    }

    private static function skipWhitespace(string $expression, int &$index): void
    {
        $length = strlen($expression);
        while ($index < $length && ctype_space($expression[$index])) {
            $index++;
        }
    }
}
