<?php
// SPDX-License-Identifier: GPL-3.0-or-later

namespace SitemapManager;

/**
 * Static mode (PRD F-13): writes sitemap files into the WHMCS web root, atomically.
 * Only plain file names matching NAME are ever written or deleted, and a file this module
 * did not create is never overwritten (protects a main-site sitemap.xml).
 */
final class StaticWriter
{
    public const NAME = '/^[a-z0-9-]+\.xml$/';

    /**
     * Static mode: write the files. Dynamic mode: remove our old static files, which would shadow the rewrite.
     * $remember receives the names this module owns afterwards; it runs even when the write fails,
     * so the next run may overwrite what this one left behind.
     *
     * @param array<string,string>       $files    name => xml
     * @param list<string>               $previous names owned before this run
     * @param callable(list<string>): void $remember
     * @return ?string warning key, or null
     */
    public static function publish(string $dir, string $mode, array $files, array $previous, callable $remember): ?string
    {
        if ($mode === 'static') {
            self::check($dir, array_keys($files), $previous);
            try {
                self::write($dir, $files, $previous);
            } finally {
                $remember(self::owned($dir, array_keys($files), $previous));
            }
            return null;
        }
        $left = self::remove($dir, $previous);
        $remember($left);
        return $left ? 'warn_stale_static' : null;
    }

    public static function canWrite(string $dir): bool
    {
        return is_dir($dir) && is_writable($dir);
    }

    /**
     * @param array<string,string> $files    name => xml
     * @param list<string>         $previous names written by the last successful run
     */
    public static function write(string $dir, array $files, array $previous): void
    {
        $dir = rtrim($dir, '/\\');
        self::check($dir, array_keys($files), $previous);
        $tmp = [];
        try {
            foreach ($files as $name => $xml) {
                $path = "$dir/.$name." . bin2hex(random_bytes(4)) . '.tmp';
                if (file_put_contents($path, $xml) !== strlen($xml)) {
                    throw new \RuntimeException("Could not write $path");
                }
                $tmp[$name] = $path;
            }
            foreach ($tmp as $name => $path) {
                if (!rename($path, "$dir/$name")) {
                    throw new \RuntimeException("Could not move $path to $dir/$name");
                }
                unset($tmp[$name]);
            }
        } finally {
            foreach ($tmp as $path) {
                @unlink($path);
            }
        }
        self::remove($dir, array_diff($previous, array_keys($files)));
    }

    /**
     * Throws if a name is unsafe or would overwrite a file this module did not create.
     *
     * @param list<string> $names
     * @param list<string> $previous
     */
    public static function check(string $dir, array $names, array $previous): void
    {
        $dir = rtrim($dir, '/\\');
        foreach ($names as $name) {
            if (!preg_match(self::NAME, $name)) {
                throw new \RuntimeException("Refusing to write unsafe file name: $name");
            }
            if (is_file("$dir/$name") && !in_array($name, $previous, true)) {
                throw new \RuntimeException("$name already exists and was not created by Sitemap Manager. Choose another file name.");
            }
        }
    }

    /**
     * Names to remember as ours after a write() that passed check(): the new set plus stale ones that could not be deleted.
     *
     * @param list<string> $written
     * @param list<string> $previous
     * @return list<string>
     */
    public static function owned(string $dir, array $written, array $previous): array
    {
        $dir = rtrim($dir, '/\\');
        $stale = array_filter(array_diff($previous, $written), fn ($n) => preg_match(self::NAME, $n) && is_file("$dir/$n"));
        return array_values(array_unique(array_merge($written, $stale)));
    }

    /**
     * @param iterable<string> $names
     * @return list<string> names that could not be deleted and still exist
     */
    public static function remove(string $dir, iterable $names): array
    {
        $dir = rtrim($dir, '/\\');
        $left = [];
        foreach ($names as $name) {
            if (is_string($name) && preg_match(self::NAME, $name) && is_file("$dir/$name")) {
                @unlink("$dir/$name");
                if (is_file("$dir/$name")) {
                    $left[] = $name;
                }
            }
        }
        return $left;
    }
}
