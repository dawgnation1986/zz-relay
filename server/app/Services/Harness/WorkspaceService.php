<?php

namespace App\Services\Harness;

use InvalidArgumentException;
use RuntimeException;

class WorkspaceService
{
    public function root(): string
    {
        $configured = (string) config('harness.workspace', '');
        if ($configured === '') {
            $configured = storage_path('app/harness-workspace');
        }

        if (! is_dir($configured) && ! mkdir($configured, 0775, true) && ! is_dir($configured)) {
            throw new RuntimeException('工作目录无法创建');
        }

        $root = realpath($configured);
        if ($root === false || ! is_dir($root)) {
            throw new RuntimeException('工作目录不可用');
        }

        return $root;
    }

    public function label(): string
    {
        return basename($this->root());
    }

    public function listFiles(string $path = '.', int $depth = 2, bool $includeHidden = false): array
    {
        $relative = $this->relativePath($path);
        $base = $this->existingPath($relative);

        if (! is_dir($base)) {
            throw new InvalidArgumentException('路径不是目录');
        }

        $depth = max(1, min(4, $depth));
        $maxEntries = max(10, (int) config('harness.max_list_entries', 200));
        $entries = [];
        $truncated = false;

        $walk = function (string $dir, string $prefix, int $remaining) use (&$walk, &$entries, &$truncated, $maxEntries, $includeHidden): void {
            $items = @scandir($dir);
            if ($items === false) {
                return;
            }

            foreach ($items as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }
                if (! $includeHidden && str_starts_with($item, '.')) {
                    continue;
                }

                $full = $dir.DIRECTORY_SEPARATOR.$item;
                $relative = ltrim($prefix.'/'.$item, '/');
                $isLink = is_link($full);
                $type = $isLink ? 'link' : (is_dir($full) ? 'dir' : 'file');

                $entry = [
                    'name' => $item,
                    'path' => $relative,
                    'type' => $type,
                ];
                if ($type === 'file') {
                    $entry['size'] = is_readable($full) ? (int) filesize($full) : 0;
                    $entry['modified_at'] = date('Y-m-d H:i:s', (int) filemtime($full));
                }

                $entries[] = $entry;
                if (count($entries) >= $maxEntries) {
                    $truncated = true;

                    return;
                }

                if ($type === 'dir' && $remaining > 1) {
                    $walk($full, $relative, $remaining - 1);
                    if ($truncated) {
                        return;
                    }
                }
            }
        };

        $walk($base, $relative === '.' ? '' : $relative, $depth);

        usort($entries, function (array $a, array $b): int {
            if ($a['type'] !== $b['type']) {
                return $a['type'] === 'dir' ? -1 : 1;
            }

            return strcasecmp($a['name'], $b['name']);
        });

        return [
            'workspace' => $this->label(),
            'path' => $relative,
            'entries' => $entries,
            'truncated' => $truncated,
        ];
    }

    public function readFile(string $path, int $maxChars = 20000): array
    {
        $relative = $this->relativePath($path);
        if ($relative === '.') {
            throw new InvalidArgumentException('请指定文件路径');
        }

        $target = $this->existingPath($relative);
        if (! is_file($target)) {
            throw new InvalidArgumentException('路径不是文件');
        }

        $maxBytes = max(1000, (int) config('harness.max_read_bytes', 200000));
        $maxChars = max(100, min(100000, $maxChars));
        $size = (int) filesize($target);

        $handle = @fopen($target, 'rb');
        if ($handle === false) {
            throw new RuntimeException('文件无法读取');
        }

        $content = (string) fread($handle, $maxBytes + 4);
        fclose($handle);

        if (str_contains($content, "\0")) {
            throw new InvalidArgumentException('二进制文件不支持读取');
        }

        $byteTruncated = $size > $maxBytes;
        if ($byteTruncated) {
            $content = mb_strcut($content, 0, $maxBytes, 'UTF-8');
        }

        $charTruncated = mb_strlen($content, 'UTF-8') > $maxChars;
        if ($charTruncated) {
            $content = mb_substr($content, 0, $maxChars, 'UTF-8');
        }

        return [
            'workspace' => $this->label(),
            'path' => $relative,
            'content' => $content,
            'bytes' => $size,
            'truncated' => $byteTruncated || $charTruncated,
        ];
    }

    public function writeFile(string $path, string $content, bool $createDirs = true): array
    {
        $relative = $this->relativePath($path);
        if ($relative === '.') {
            throw new InvalidArgumentException('请指定文件路径');
        }

        $maxBytes = max(1000, (int) config('harness.max_write_bytes', 200000));
        if (strlen($content) > $maxBytes) {
            throw new InvalidArgumentException('文件内容超过大小限制');
        }
        if (str_contains($content, "\0")) {
            throw new InvalidArgumentException('不支持写入二进制内容');
        }

        $target = $this->writableTarget($relative, $createDirs);
        $created = ! file_exists($target);

        if (@file_put_contents($target, $content, LOCK_EX) === false) {
            throw new RuntimeException('文件写入失败');
        }

        return [
            'workspace' => $this->label(),
            'path' => $relative,
            'bytes' => strlen($content),
            'created' => $created,
        ];
    }

    public function createDirectory(string $path): array
    {
        $relative = $this->relativePath($path);
        if ($relative === '.') {
            throw new InvalidArgumentException('请指定目录路径');
        }

        $parts = explode('/', $relative);
        $name = array_pop($parts);
        $dir = $this->root();

        foreach ($parts as $part) {
            $candidate = $dir.DIRECTORY_SEPARATOR.$part;
            if (is_link($candidate)) {
                throw new InvalidArgumentException('不能通过符号链接写入');
            }
            if (! is_dir($candidate)) {
                if (! @mkdir($candidate, 0775, true) && ! is_dir($candidate)) {
                    throw new RuntimeException('目录创建失败');
                }
            }
            $real = realpath($candidate);
            if ($real === false) {
                throw new RuntimeException('目录创建后不可用');
            }
            $this->assertInsideRoot($real);
            $dir = $real;
        }

        $target = $dir.DIRECTORY_SEPARATOR.$name;
        if (is_link($target)) {
            throw new InvalidArgumentException('不能通过符号链接写入');
        }
        if (is_dir($target)) {
            return ['workspace' => $this->label(), 'path' => $relative, 'created' => false];
        }
        if (file_exists($target)) {
            throw new InvalidArgumentException('同名文件已存在');
        }

        if (! @mkdir($target, 0775, true) && ! is_dir($target)) {
            throw new RuntimeException('目录创建失败');
        }

        $real = realpath($target);
        if ($real === false) {
            throw new RuntimeException('目录创建后不可用');
        }
        $this->assertInsideRoot($real);

        return ['workspace' => $this->label(), 'path' => $relative, 'created' => true];
    }

    private function relativePath(string $path): string
    {
        $path = str_replace('\\', '/', trim($path));
        if (str_contains($path, "\0")) {
            throw new InvalidArgumentException('路径包含非法字符');
        }
        if ($path === '' || $path === '.') {
            return '.';
        }
        if (str_starts_with($path, '/') || str_starts_with($path, '//') || preg_match('/^[A-Za-z]:/', $path)) {
            throw new InvalidArgumentException('只允许使用工作目录内的相对路径');
        }

        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                throw new InvalidArgumentException('路径不能超出工作目录');
            }
            $parts[] = $part;
        }

        return $parts === [] ? '.' : implode('/', $parts);
    }

    private function existingPath(string $relative): string
    {
        $root = $this->root();
        if ($relative === '.') {
            return $root;
        }

        $full = $root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);
        if (is_link($full)) {
            throw new InvalidArgumentException('不允许访问符号链接');
        }

        $real = realpath($full);
        if ($real === false) {
            throw new InvalidArgumentException('路径不存在');
        }
        $this->assertInsideRoot($real);

        return $real;
    }

    private function writableTarget(string $relative, bool $createDirs): string
    {
        $root = $this->root();
        $parts = explode('/', $relative);
        $name = array_pop($parts);
        $dirRelative = implode('/', $parts);

        $dir = $root;
        if ($dirRelative !== '') {
            $candidate = $root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $dirRelative);
            if (! is_dir($candidate)) {
                if (! $createDirs) {
                    throw new InvalidArgumentException('上级目录不存在');
                }
                if (! @mkdir($candidate, 0775, true) && ! is_dir($candidate)) {
                    throw new RuntimeException('上级目录创建失败');
                }
            }
            $dir = realpath($candidate);
            if ($dir === false) {
                throw new RuntimeException('上级目录不可用');
            }
            $this->assertInsideRoot($dir);
        }

        $target = $dir.DIRECTORY_SEPARATOR.$name;
        if (is_link($target)) {
            throw new InvalidArgumentException('不能通过符号链接写入');
        }
        if (file_exists($target) && is_dir($target)) {
            throw new InvalidArgumentException('目标路径是目录');
        }

        return $target;
    }

    private function assertInsideRoot(string $path): void
    {
        $root = rtrim($this->root(), DIRECTORY_SEPARATOR);
        $compareRoot = DIRECTORY_SEPARATOR === '\\' ? strtolower($root) : $root;
        $comparePath = DIRECTORY_SEPARATOR === '\\' ? strtolower($path) : $path;

        if ($comparePath !== $compareRoot && ! str_starts_with($comparePath, $compareRoot.DIRECTORY_SEPARATOR)) {
            throw new InvalidArgumentException('路径超出工作目录');
        }
    }
}
