<?php
// SPDX-License-Identifier: GPL-3.0-or-later

namespace SitemapManager;

/**
 * Custom URLs (PRD F-08). One per line: url[,priority[,changefreq]]. Lines starting with # are comments.
 * Every URL must live under the WHMCS System URL (same scheme, host and base path).
 */
final class CustomUrls
{
    /**
     * @return array{0: list<array{loc:string,priority:?string,changefreq:?string}>, 1: list<string>}
     *         [valid rows, error lines]
     */
    public static function parse(string $text, string $systemUrl): array
    {
        $rows = [];
        $errors = [];
        foreach (preg_split('/\R/', $text) as $i => $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            $cols = array_map('trim', explode(',', $line));
            $loc = $cols[0];
            $priority = $cols[1] ?? '';
            $freq = strtolower($cols[2] ?? '');
            if (count($cols) > 3
                || !self::validLoc($loc, $systemUrl)
                || ($priority !== '' && !SitemapBuilder::validPriority($priority))
                || ($freq !== '' && !in_array($freq, SitemapBuilder::FREQS, true))) {
                $errors[] = ($i + 1) . ': ' . $line;
                continue;
            }
            $rows[] = [
                'loc'        => $loc,
                'priority'   => $priority === '' ? null : $priority,
                'changefreq' => $freq === '' ? null : $freq,
            ];
        }
        return [$rows, $errors];
    }

    /** @param iterable<array{loc:string,priority:?string,changefreq:?string}> $rows */
    public static function format(iterable $rows): string
    {
        $lines = [];
        foreach ($rows as $r) {
            $lines[] = rtrim($r['loc'] . ',' . ($r['priority'] ?? '') . ',' . ($r['changefreq'] ?? ''), ',');
        }
        return implode("\n", $lines);
    }

    public static function validLoc(string $loc, string $systemUrl): bool
    {
        if (strlen($loc) > 2048 || preg_match('/\s/', $loc) || filter_var($loc, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $scheme = strtolower((string) parse_url($loc, PHP_URL_SCHEME));
        if ($scheme !== 'http' && $scheme !== 'https') {
            return false;
        }
        $base = strtolower(rtrim($systemUrl, '/') . '/');
        $lower = strtolower($loc);
        return str_starts_with($lower, $base) || $lower === rtrim($base, '/');
    }
}
