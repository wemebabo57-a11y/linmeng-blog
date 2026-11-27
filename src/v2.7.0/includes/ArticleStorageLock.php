<?php

/**
 * Backups retain immutable Markdown sources until the ZIP has finished reading
 * them. Publishing a new source remains possible; deleting an old source waits.
 */
class ArticleStorageLock
{
    public static function acquire(string $root, bool $exclusive)
    {
        $directory = rtrim($root, '/\\') . '/cache';
        if (!is_dir($directory) && !@mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new RuntimeException('无法创建文章存储锁目录');
        }
        $handle = @fopen($directory . '/article-storage.lock', 'c');
        if ($handle === false) {
            throw new RuntimeException('无法打开文章存储锁');
        }
        if (!flock($handle, $exclusive ? LOCK_EX : LOCK_SH)) {
            fclose($handle);
            throw new RuntimeException('无法获取文章存储锁');
        }
        return $handle;
    }

    public static function release($handle): void
    {
        if (is_resource($handle)) {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
