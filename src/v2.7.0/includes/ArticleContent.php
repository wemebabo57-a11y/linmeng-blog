<?php
require_once __DIR__ . '/Markdown.php';
require_once __DIR__ . '/ArticleStorageLock.php';

/**
 * Article body storage facade.
 * Existing database HTML remains untouched. Markdown articles keep a rendered
 * snapshot in the database and a source file under includes/articles.
 */
class ArticleContent {
    const REFERENCE_PREFIX = '<!--app-markdown:';
    const REFERENCE_SUFFIX = '-->';

    public static function storageDirectory() {
        return APP_ROOT . '/includes/articles';
    }

    public static function isMarkdownArticle(array $article) {
        return self::parseReference($article['content'] ?? '') !== null;
    }

    public static function source(array $article) {
        $reference = self::parseReference($article['content'] ?? '');
        if ($reference === null) {
            return (string)($article['content'] ?? '');
        }

        $path = self::path($reference['file']);
        $source = is_readable($path) ? file_get_contents($path) : false;
        if ($source === false || ($reference['hash'] !== '' && hash('sha256', $source) !== $reference['hash'])) {
            return '';
        }
        return $source;
    }

    public static function sourceAvailable(array $article) {
        if (!self::isMarkdownArticle($article)) {
            return true;
        }
        return self::source($article) !== '';
    }

    public static function render(array $article) {
        $reference = self::parseReference($article['content'] ?? '');
        if ($reference === null) {
            return formatArticleContent((string)($article['content'] ?? ''));
        }

        $source = self::source($article);
        if ($source !== '') {
            return Markdown::render($source);
        }

        // H1: 快照为历史渲染 HTML（可能经备份还原旁路写入），统一过白名单再输出
        $snapshot = (string)$reference['snapshot'];
        if (class_exists('Security') && method_exists('Security', 'xssCleanHtml')) {
            return Security::xssCleanHtml($snapshot);
        }
        return $snapshot;
    }

    public static function plainText(array $article) {
        if (self::isMarkdownArticle($article)) {
            $source = self::source($article);
            if ($source !== '') {
                $source = preg_replace('/```[\s\S]*?```/u', ' ', $source);
                $source = preg_replace('/!\[([^\]]*)\]\([^)]*\)/u', '$1', $source);
                $source = preg_replace('/\[([^\]]+)\]\([^)]*\)/u', '$1', $source);
                $source = preg_replace('/[#>*_`~\-]+/u', ' ', $source);
                return trim(preg_replace('/\s+/u', ' ', $source));
            }
        }

        return trim(preg_replace('/\s+/u', ' ', strip_tags((string)($article['content'] ?? ''))));
    }

    public static function databaseValue($markdown, $slug) {
        return self::referenceValue($markdown, self::fileName($slug));
    }

    private static function referenceValue($markdown, $file) {
        $snapshot = Markdown::render($markdown);
        $normalized = rtrim((string)$markdown) . "\n";
        return self::REFERENCE_PREFIX . $file . ':' . hash('sha256', $normalized) . self::REFERENCE_SUFFIX . "\n" . $snapshot;
    }

    public static function prepareMarkdown($markdown, $slug) {
        $directory = self::storageDirectory();
        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new RuntimeException('无法创建 Markdown 文章目录');
        }
        if (!is_writable($directory)) {
            throw new RuntimeException('Markdown 文章目录不可写');
        }

        // Each save publishes a separate source. A failed database write must
        // never overwrite the source referenced by the current database row.
        $file = substr(self::fileName($slug), 0, -3) . '-' . bin2hex(random_bytes(8)) . '.md';
        $pending = self::path($file) . '.pending-' . bin2hex(random_bytes(6));
        $content = self::referenceValue($markdown, $file);
        $source = rtrim((string)$markdown) . "\n";
        if (@file_put_contents($pending, $source, LOCK_EX) !== strlen($source)) {
            @unlink($pending);
            throw new RuntimeException('Markdown 临时文件写入失败');
        }

        return [
            'content' => $content,
            'file' => $file,
            'pending' => $pending,
            'published' => false
        ];
    }

    public static function commitPrepared(array &$prepared) {
        $pending = (string)($prepared['pending'] ?? '');
        $file = (string)($prepared['file'] ?? '');
        if ($pending === '' || !is_file($pending)) {
            throw new RuntimeException('Markdown 临时文件不存在');
        }
        $path = self::path($file);
        if (file_exists($path) || !@rename($pending, $path)) {
            throw new RuntimeException('Markdown 文件发布失败');
        }
        $prepared['published'] = true;
    }

    public static function discardPrepared(array $prepared) {
        $pending = (string)($prepared['pending'] ?? '');
        if ($pending !== '' && is_file($pending)) {
            @unlink($pending);
        }
        // Called only when the article database write did not succeed.
        if (!empty($prepared['published'])) {
            self::deleteFile((string)$prepared['file']);
        }
    }

    public static function cleanupPrevious($previousContent, $currentContent) {
        $previous = self::parseReference($previousContent);
        $current = self::parseReference($currentContent);
        if ($previous !== null && ($current === null || $previous['file'] !== $current['file'])) {
            self::deleteFile($previous['file']);
        }
    }

    public static function deleteForContent($content) {
        $reference = self::parseReference($content);
        if ($reference !== null) {
            self::deleteFile($reference['file']);
        }
    }

    private static function parseReference($content) {
        $content = (string)$content;
        // 兼容 2.5.x 及更早版本写入的 lm-markdown 引用，避免升级后旧文章失联。
        if (!preg_match('/^<!--(?:app|lm)-markdown:([a-z0-9][a-z0-9._-]*\.md)(?::([a-f0-9]{64}))?-->(?:\r?\n)?/i', $content, $match)) {
            return null;
        }
        return [
            'file' => strtolower($match[1]),
            'hash' => strtolower($match[2] ?? ''),
            'snapshot' => substr($content, strlen($match[0]))
        ];
    }

    private static function fileName($slug) {
        $originalSlug = trim((string)$slug);
        $slug = strtolower($originalSlug);
        $slug = preg_replace('/[^a-z0-9_-]+/', '-', $slug);
        $slug = trim($slug, '-_');
        if ($slug === '') {
            $slug = 'article';
        }
        return substr($slug, 0, 100) . '-' . substr(sha1($originalSlug), 0, 12) . '.md';
    }

    private static function path($file) {
        if (!preg_match('/^[a-z0-9][a-z0-9._-]*\.md$/i', (string)$file)) {
            throw new InvalidArgumentException('非法 Markdown 文件名');
        }
        return self::storageDirectory() . DIRECTORY_SEPARATOR . $file;
    }

    private static function deleteFile($file) {
        $path = self::path($file);
        $lock = null;
        try {
            $lock = ArticleStorageLock::acquire(APP_ROOT, true);
            if (is_file($path)) {
                @unlink($path);
            }
        } catch (Throwable $e) {
            // A saved article must remain usable even if cleanup cannot lock.
            // Retaining an obsolete source is safer than deleting during export.
            error_log('Markdown source cleanup deferred: ' . $e->getMessage());
        } finally {
            ArticleStorageLock::release($lock);
        }
    }
}
