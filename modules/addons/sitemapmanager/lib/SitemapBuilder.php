<?php
// SPDX-License-Identifier: GPL-3.0-or-later

namespace SitemapManager;

/**
 * Builds sitemaps.org 0.9 urlset and sitemapindex documents (PRD F-11, F-12).
 */
final class SitemapBuilder
{
    public const NS = 'http://www.sitemaps.org/schemas/sitemap/0.9';
    public const FREQS = ['always', 'hourly', 'daily', 'weekly', 'monthly', 'yearly', 'never'];

    private const HEAD = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n";

    public function __construct(
        private int $maxUrls = 50000,
        private int $maxBytes = 52428800,
    ) {
    }

    /**
     * Split URLs into as many urlset documents as the protocol limits require.
     *
     * @param iterable<array{loc:string,lastmod?:mixed,priority?:?string,changefreq?:?string}> $urls
     * @return list<string>
     */
    public function urlsets(iterable $urls): array
    {
        $open = self::HEAD . '<urlset xmlns="' . self::NS . "\">\n";
        $close = "</urlset>\n";
        $out = [];
        $buf = '';
        $count = 0;
        foreach ($urls as $url) {
            $entry = $this->entry($url);
            if ($count > 0 && ($count >= $this->maxUrls
                || strlen($open) + strlen($buf) + strlen($entry) + strlen($close) > $this->maxBytes)) {
                $out[] = $open . $buf . $close;
                $buf = '';
                $count = 0;
            }
            $buf .= $entry;
            $count++;
        }
        if ($count > 0) {
            $out[] = $open . $buf . $close;
        }
        return $out;
    }

    /** @param list<string> $locs */
    public function index(array $locs): string
    {
        $xml = self::HEAD . '<sitemapindex xmlns="' . self::NS . "\">\n";
        foreach ($locs as $loc) {
            $xml .= '  <sitemap><loc>' . self::esc($loc) . "</loc></sitemap>\n";
        }
        return $xml . "</sitemapindex>\n";
    }

    /** W3C datetime, or null for empty/zero/unparseable dates. */
    public static function w3c(mixed $value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format(DATE_W3C);
        }
        if (!is_string($value) || trim($value) === '' || str_starts_with($value, '0000-00-00')) {
            return null;
        }
        try {
            return (new \DateTimeImmutable($value))->format(DATE_W3C);
        } catch (\Exception) {
            return null;
        }
    }

    public static function validPriority(mixed $p): bool
    {
        // A decimal from 0.0 to 1.0 as written, so it can go into the XML unchanged (no rounding, no "1e-1").
        // At most two decimals: the custom URL priority column holds 4 characters.
        return (is_string($p) || is_int($p) || is_float($p)) && preg_match('/^(0(\.\d{1,2})?|1(\.0{1,2})?)$/', (string) $p) === 1;
    }

    private function entry(array $url): string
    {
        $xml = "  <url>\n    <loc>" . self::esc($url['loc']) . "</loc>\n";
        $lastmod = self::w3c($url['lastmod'] ?? null);
        if ($lastmod !== null) {
            $xml .= "    <lastmod>$lastmod</lastmod>\n";
        }
        $freq = $url['changefreq'] ?? null;
        if (in_array($freq, self::FREQS, true)) {
            $xml .= "    <changefreq>$freq</changefreq>\n";
        }
        $priority = $url['priority'] ?? null;
        if (self::validPriority($priority)) {
            $xml .= "    <priority>$priority</priority>\n";
        }
        return $xml . "  </url>\n";
    }

    private static function esc(string $s): string
    {
        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
