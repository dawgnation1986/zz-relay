<?php

namespace App\Services\Relay;

class TokenCounter
{
    /**
     * 粗略估算文本 token 数：中日韩字符按 1 token，其它字符按 4 字符 1 token。
     */
    public static function estimateText(string $text): int
    {
        if ($text === '') {
            return 0;
        }

        $cjk = preg_match_all('/[\x{4e00}-\x{9fff}\x{3040}-\x{30ff}\x{ac00}-\x{d7af}]/u', $text);
        $total = mb_strlen($text, 'UTF-8');
        $other = max(0, $total - (int) $cjk);

        return (int) $cjk + (int) ceil($other / 4);
    }

    public static function estimateMessages(array $messages): int
    {
        $tokens = 3;

        foreach ($messages as $message) {
            $tokens += 4;
            $content = $message['content'] ?? '';

            if (is_string($content)) {
                $tokens += self::estimateText($content);
                continue;
            }

            if (is_array($content)) {
                foreach ($content as $part) {
                    if (is_string($part)) {
                        $tokens += self::estimateText($part);
                    } elseif (is_array($part)) {
                        if (isset($part['text']) && is_string($part['text'])) {
                            $tokens += self::estimateText($part['text']);
                        } elseif (($part['type'] ?? '') === 'image_url') {
                            $tokens += 85;
                        }
                    }
                }
            }
        }

        return $tokens;
    }

    public static function estimatePrompt(array $payload): int
    {
        if (isset($payload['messages']) && is_array($payload['messages'])) {
            return self::estimateMessages($payload['messages']);
        }

        if (isset($payload['prompt'])) {
            $prompt = $payload['prompt'];

            return is_array($prompt)
                ? array_sum(array_map(fn ($p) => is_string($p) ? self::estimateText($p) : 0, $prompt))
                : self::estimateText((string) $prompt);
        }

        return 0;
    }
}
