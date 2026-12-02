<?php
// SPDX-License-Identifier: GPL-3.0-or-later

namespace SitemapManager;

/**
 * Exclusions (PRD F-19): per item ("type:id") and wildcard URL patterns.
 * A pattern starting with http(s):// matches the full URL; otherwise it matches path + query.
 */
final class UrlFilter
{
    /** @var array<string,true> */
    private array $keys;
    /** @var list<string> */
    private array $regexes = [];
    private string $base;

    /**
     * @param list<string> $excludedKeys
     * @param list<string> $patterns
     * @param string       $basePath path of the WHMCS System URL, e.g. "/billing/"; patterns may be written relative to it
     */
    public function __construct(array $excludedKeys, array $patterns, string $basePath = '/')
    {
        $this->keys = array_fill_keys($excludedKeys, true);
        $this->base = rtrim($basePath, '/') . '/';
        foreach ($patterns as $p) {
            $p = trim($p);
            if ($p !== '') {
                $this->regexes[] = '#^' . str_replace('\*', '.*', preg_quote($p, '#')) . '$#i';
            }
        }
    }

    public function excludes(array $item): bool
    {
        if (isset($item['type'], $item['id']) && isset($this->keys[$item['type'] . ':' . $item['id']])) {
            return true;
        }
        if (!$this->regexes) {
            return false;
        }
        $parts = parse_url($item['loc']) ?: [];
        $path = $parts['path'] ?? '/';
        $query = isset($parts['query']) ? '?' . $parts['query'] : '';
        $subjects = [$item['loc'], $path . $query];
        if ($this->base !== '/' && str_starts_with($path, $this->base)) {
            $subjects[] = '/' . substr($path, strlen($this->base)) . $query; // "/billing/store/x" -> "/store/x"
        }
        foreach ($this->regexes as $re) {
            foreach ($subjects as $s) {
                if (preg_match($re, $s)) {
                    return true;
                }
            }
        }
        return false;
    }
}
