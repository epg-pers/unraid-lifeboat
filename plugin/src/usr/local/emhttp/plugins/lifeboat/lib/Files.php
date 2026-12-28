<?php

declare(strict_types=1);

namespace Lifeboat;

use RuntimeException;

/**
 * Small filesystem helpers. Writes are atomic so a crash never leaves half a file.
 */
final class Files
{
    public static function ensureDir(string $dir, int $mode = 0700): void
    {
        if (!is_dir($dir) && !@mkdir($dir, $mode, true) && !is_dir($dir)) {
            throw new RuntimeException("Could not create folder $dir");
        }
    }

    /**
     * @param array<mixed> $data
     */
    public static function writeJson(string $file, array $data, int $mode = 0600): void
    {
        self::writeAtomic($file, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n", $mode);
    }

    public static function writeAtomic(string $file, string $content, int $mode = 0600): void
    {
        self::ensureDir(dirname($file));
        $tmp = $file . '.tmp.' . getmypid();
        if (file_put_contents($tmp, $content) === false) {
            throw new RuntimeException("Could not write $tmp");
        }
        @chmod($tmp, $mode);
        if (!@rename($tmp, $file)) {
            @unlink($tmp);
            throw new RuntimeException("Could not replace $file");
        }
    }

    /**
     * @return array<mixed>|null null when the file is missing or not valid JSON
     */
    public static function readJson(string $file): ?array
    {
        if (!is_file($file)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($file), true);
        return is_array($data) ? $data : null;
    }

    public static function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                self::removeTree($path . '/' . $entry);
            }
        }
        @rmdir($path);
    }

    /**
     * Copies a file or folder, keeping modes and times. Existing files are overwritten.
     */
    public static function copyTree(string $from, string $to): void
    {
        if (is_link($from)) {
            @unlink($to);
            symlink((string) readlink($from), $to);
            return;
        }
        if (is_file($from)) {
            self::ensureDir(dirname($to), 0755);
            if (!copy($from, $to)) {
                throw new RuntimeException("Could not copy $from to $to");
            }
            @chmod($to, fileperms($from) & 0777);
            @touch($to, (int) filemtime($from));
            return;
        }
        if (!is_dir($from)) {
            return;
        }
        self::ensureDir($to, 0755);
        foreach (scandir($from) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                self::copyTree($from . '/' . $entry, $to . '/' . $entry);
            }
        }
    }
}
