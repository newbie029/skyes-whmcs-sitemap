<?php
// SPDX-License-Identifier: GPL-3.0-or-later

namespace SitemapManager;

/**
 * robots.txt of the domain the WHMCS System URL lives on: where it is, and keeping a "Sitemap:" line in it.
 */
final class Robots
{
    /**
     * robots.txt must sit at the domain root. With WHMCS in a subfolder (/billing/) that is the parent folder,
     * found by removing the URL path from the end of the WHMCS folder. Null when they do not line up.
     */
    public static function path(string $rootDir, string $systemUrl): ?string
    {
        $dir = rtrim(str_replace('\\', '/', $rootDir), '/');
        $sub = trim((string) parse_url($systemUrl, PHP_URL_PATH), '/');
        if ($sub !== '') {
            if (!str_ends_with(strtolower($dir), '/' . strtolower($sub))) {
                return null;
            }
            $dir = substr($dir, 0, -strlen($sub) - 1);
        }
        return $dir . '/robots.txt';
    }

    /** @param list<string> $urls */
    public static function listsSitemap(string $robots, array $urls): bool
    {
        preg_match_all('/^\s*sitemap\s*:\s*(\S+)/im', $robots, $m);
        return (bool) array_intersect($m[1], $urls);
    }

    /**
     * $robots with a "Sitemap: $url" line. The line this module added before ($previous) is removed when the URL changed.
     * Unchanged when the line is already there; an empty file becomes an allow-all robots.txt.
     */
    public static function withSitemap(string $robots, string $url, string $previous = ''): string
    {
        if ($previous !== '' && $previous !== $url) {
            $robots = preg_replace('/^[ \t]*sitemap[ \t]*:[ \t]*' . preg_quote($previous, '/') . '[ \t]*(\R|$)/im', '', $robots) ?? $robots;
        }
        if (self::listsSitemap($robots, [$url])) {
            return $robots;
        }
        $robots = rtrim($robots);
        return ($robots === '' ? "User-agent: *\nAllow: /\n" : $robots . "\n") . "\nSitemap: $url\n";
    }

    public static function read(string $path): string
    {
        return is_file($path) ? (string) file_get_contents($path) : '';
    }

    /** Atomic write: a crawler never sees a half-written robots.txt. */
    public static function save(string $path, string $content): void
    {
        $tmp = dirname($path) . '/.robots.txt.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, $content) !== strlen($content) || !@rename($tmp, $path)) {
            @unlink($tmp);
            throw new \RuntimeException("Could not write $path");
        }
    }
}
