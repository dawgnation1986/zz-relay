<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class WebSearchService
{
    /**
     * 使用 Bing 搜索结果做轻量联网检索，不依赖额外 API Key。
     *
     * @return array<int, array{title: string, url: string, snippet: string, source: string}>
     */
    public function search(string $query, int $limit = 5): array
    {
        $query = $this->normalizeQuery($query);
        $limit = max(1, min(8, $limit));

        if ($query === '') {
            return [];
        }

        if (mb_strlen($query) > 200) {
            $query = mb_substr($query, 0, 200);
        }

        $cacheKey = 'web-search:'.sha1(mb_strtolower($query).'|'.$limit);

        return Cache::remember($cacheKey, now()->addMinutes(10), function () use ($query, $limit) {
            $lastError = null;
            $weather = $this->weatherResult($query);

            foreach ($this->endpoints($query) as $url) {
                try {
                    $response = $this->client()->get($url);

                    if (! $response->successful()) {
                        $lastError = '搜索服务返回 HTTP '.$response->status();

                        continue;
                    }

                    $results = $this->parse($response->body(), $limit);

                    if ($results !== []) {
                        if ($weather) {
                            array_unshift($results, $weather);
                            $results = array_slice($results, 0, $limit);
                        }

                        return $results;
                    }

                    $lastError = '没有解析到搜索结果';
                } catch (\Throwable $e) {
                    $lastError = $e->getMessage();
                }
            }

            if ($weather) {
                return [$weather];
            }

            throw new RuntimeException($lastError ?: '联网搜索暂时不可用');
        });
    }

    /**
     * 天气类问题优先取一份实时观测，避免搜索结果只有预报入口、没有实际温度。
     * 明天/后天/昨天等日期查询仍交给网页搜索处理。
     */
    private function weatherResult(string $query): ?array
    {
        if (! preg_match('/天气|气温|温度/u', $query) || preg_match('/明天|后天|昨天/u', $query)) {
            return null;
        }

        $location = preg_replace(
            '/(今天|今日|现在|当前|实时|此刻|目前|天气|气温|温度|预报|查询|怎么样|如何|多少度|多少摄氏度|[，。？！?!,.\s])/u',
            '',
            $query
        ) ?? '';
        $location = trim($location);

        if ($location === '' || mb_strlen($location) > 20) {
            return null;
        }

        try {
            $options = [];
            $ca = storage_path('cacert.pem');
            if (is_file($ca)) {
                $options['verify'] = $ca;
            }

            $response = Http::withHeaders([
                'User-Agent' => 'ZZ-Relay/1.0',
                'Accept' => 'application/json',
            ])->withOptions($options)->connectTimeout(5)->timeout(8)->get(
                'https://wttr.in/'.rawurlencode($location).'?format=j1'
            );

            if (! $response->successful()) {
                return null;
            }

            $current = $response->json('current_condition.0');
            if (! is_array($current)) {
                return null;
            }

            $description = $this->weatherLabel((string) ($current['weatherDesc'][0]['value'] ?? ''));
            $temperature = (string) ($current['temp_C'] ?? '');
            $feelsLike = (string) ($current['FeelsLikeC'] ?? '');
            $humidity = (string) ($current['humidity'] ?? '');
            $windDirection = strtr((string) ($current['winddir16Point'] ?? ''), [
                'N' => '北',
                'NE' => '东北',
                'E' => '东',
                'SE' => '东南',
                'S' => '南',
                'SW' => '西南',
                'W' => '西',
                'NW' => '西北',
            ]);
            $wind = trim($windDirection.' '.(string) ($current['windspeedKmph'] ?? '').' km/h');
            $observed = (string) ($current['observation_time'] ?? '');
            $observedAt = strtotime($observed);
            if ($observedAt !== false) {
                $observed = date('H:i', $observedAt);
            }

            $parts = [];
            if ($temperature !== '') {
                $parts[] = '当前 '.$temperature.'°C';
            }
            if ($feelsLike !== '') {
                $parts[] = '体感 '.$feelsLike.'°C';
            }
            if ($description !== '') {
                $parts[] = $description;
            }
            if ($humidity !== '') {
                $parts[] = '湿度 '.$humidity.'%';
            }
            if ($wind !== '') {
                $parts[] = $wind;
            }
            if ($observed !== '') {
                $parts[] = '观测时间 '.$observed;
            }

            if ($parts === []) {
                return null;
            }

            return [
                'title' => '实时天气 · '.$location,
                'url' => 'https://wttr.in/'.rawurlencode($location),
                'snippet' => implode('，', $parts).'。',
                'source' => 'wttr.in',
            ];
        } catch (\Throwable) {
            return null;
        }
    }

    private function weatherLabel(string $description): string
    {
        $description = trim($description);
        $labels = [
            'Sunny' => '晴',
            'Clear' => '晴',
            'Partly cloudy' => '局部多云',
            'Cloudy' => '多云',
            'Overcast' => '阴',
            'Mist' => '薄雾',
            'Fog' => '雾',
            'Patchy rain nearby' => '附近有阵雨',
            'Light rain' => '小雨',
            'Moderate rain' => '中雨',
            'Heavy rain' => '大雨',
            'Light drizzle' => '毛毛雨',
            'Patchy light rain' => '零星小雨',
            'Thundery outbreaks possible' => '可能有雷阵雨',
            'Patchy snow nearby' => '附近有阵雪',
            'Light snow' => '小雪',
            'Moderate snow' => '中雪',
            'Heavy snow' => '大雪',
        ];

        return $labels[$description] ?? $description;
    }

    /**
     * 天气类问题去掉“今天/现在”等口语词，搜索页更容易返回实时天气卡片；
     * 明天、后天、昨天等时间词保留，避免改变用户要查询的日期。
     */
    private function normalizeQuery(string $query): string
    {
        $query = trim(preg_replace('/\s+/u', ' ', $query) ?? '');

        if (preg_match('/天气|气温|温度/u', $query)) {
            $query = preg_replace('/(今天|今日|现在|当前|实时|此刻|目前)/u', '', $query) ?? $query;
            $query = preg_replace('/(怎么样|如何|多少度|多少摄氏度)/u', '', $query) ?? $query;
            $query = trim(preg_replace('/\s+/u', ' ', $query) ?? '');
        }

        return $query;
    }

    /**
     * @return array<int, string>
     */
    private function endpoints(string $query): array
    {
        $params = http_build_query([
            'q' => $query,
            'setlang' => 'zh-Hans',
            'cc' => 'cn',
        ]);

        return [
            'https://cn.bing.com/search?'.$params,
            'https://www.bing.com/search?'.$params,
        ];
    }

    private function client(): \Illuminate\Http\Client\PendingRequest
    {
        $options = [];

        $ca = storage_path('cacert.pem');
        if (is_file($ca)) {
            $options['verify'] = $ca;
        }

        return Http::withHeaders([
            'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36',
            'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
            'Accept-Language' => 'zh-CN,zh;q=0.9,en;q=0.6',
        ])->withOptions($options)->connectTimeout(5)->timeout(15);
    }

    /**
     * @return array<int, array{title: string, url: string, snippet: string, source: string}>
     */
    private function parse(string $html, int $limit): array
    {
        if ($html === '' || ! str_contains($html, 'b_algo')) {
            return [];
        }

        $previous = libxml_use_internal_errors(true);
        $dom = new \DOMDocument();
        $loaded = $dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (! $loaded) {
            return [];
        }

        $xpath = new \DOMXPath($dom);
        $nodes = $xpath->query('//li[contains(concat(" ", normalize-space(@class), " "), " b_algo ")]');

        if (! $nodes) {
            return [];
        }

        $results = [];
        $seen = [];

        foreach ($nodes as $node) {
            $link = $xpath->query('.//h2/a', $node)->item(0);

            if (! $link) {
                continue;
            }

            $url = trim($link->getAttribute('href'));
            if ($url === '' || ! preg_match('#^https?://#i', $url)) {
                continue;
            }

            $url = $this->resolveBingUrl($url);

            if (isset($seen[$url])) {
                continue;
            }

            $title = $this->text($link->textContent);
            if ($title === '') {
                continue;
            }

            $snippet = '';
            foreach (['.//div[contains(@class,"b_caption")]//p', './/p', './/div[contains(@class,"b_lineclamp")]'] as $expression) {
                $snippetNode = $xpath->query($expression, $node)->item(0);
                if ($snippetNode) {
                    $snippet = $this->text($snippetNode->textContent);
                    if ($snippet !== '') {
                        break;
                    }
                }
            }

            if (mb_strlen($snippet) > 300) {
                $snippet = mb_substr($snippet, 0, 300).'…';
            }

            $host = parse_url($url, PHP_URL_HOST) ?: '';

            $results[] = [
                'title' => $title,
                'url' => $url,
                'snippet' => $snippet,
                'source' => $host,
            ];
            $seen[$url] = true;

            if (count($results) >= $limit) {
                break;
            }
        }

        return $results;
    }

    private function resolveBingUrl(string $url): string
    {
        if (! str_contains($url, 'bing.com/ck/a')) {
            return $url;
        }

        $query = parse_url($url, PHP_URL_QUERY);
        if (! $query) {
            return $url;
        }

        parse_str($query, $params);
        $encoded = (string) ($params['u'] ?? '');

        if (str_starts_with($encoded, 'a1')) {
            $encoded = substr($encoded, 2);
        }

        if ($encoded === '') {
            return $url;
        }

        $encoded = strtr($encoded, '-_', '+/');
        $encoded .= str_repeat('=', (4 - strlen($encoded) % 4) % 4);
        $decoded = base64_decode($encoded, true);

        return $decoded && preg_match('#^https?://#i', $decoded) ? $decoded : $url;
    }

    private function text(string $value): string
    {
        $value = html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(preg_replace('/\s+/u', ' ', $value) ?? '');
    }
}
