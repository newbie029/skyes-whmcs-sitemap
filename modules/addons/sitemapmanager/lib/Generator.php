<?php
// SPDX-License-Identifier: GPL-3.0-or-later

namespace SitemapManager;

/**
 * Turns enabled features into a sitemap index plus one or more child sitemaps per feature.
 * Pure: no WHMCS calls, no I/O. Any source exception aborts the whole run.
 */
final class Generator
{
    public function __construct(
        private SourceProvider $source,
        private SitemapBuilder $builder,
    ) {
    }

    /**
     * @param array<string,string>     $settings
     * @param callable(string): string $childLoc public URL of a child sitemap file
     * @param string                   $indexName e.g. "sitemap.xml"; children are "<base>-<feature>[-n].xml"
     * @return array{files: array<string,string>, counts: array<string,int>, skipped: array<string,string>}
     */
    public function run(array $settings, UrlFilter $filter, callable $childLoc, string $indexName): array
    {
        $base = substr($indexName, 0, -4);
        $options = Features::subOptions($settings);
        $children = [];
        $locs = [];
        $counts = [];
        $skipped = [];
        $seen = [];

        foreach (Features::resolve($settings) as $key => $feature) {
            if (!$feature['enabled']) {
                continue;
            }
            $reason = $this->source->unavailableReason($key);
            if ($reason !== null) {
                $skipped[$key] = $reason;
                continue;
            }
            $urls = [];
            foreach ($this->source->items($key, $options) as $item) {
                if (isset($seen[$item['loc']]) || $filter->excludes($item)) {
                    continue;
                }
                $seen[$item['loc']] = true;
                $urls[] = [
                    'loc'        => $item['loc'],
                    'lastmod'    => $item['lastmod'] ?? null,
                    'priority'   => $item['priority'] ?? $feature['priority'],
                    'changefreq' => $item['changefreq'] ?? $feature['changefreq'],
                ];
            }
            $counts[$key] = count($urls);
            foreach ($this->builder->urlsets($urls) as $i => $xml) {
                $name = $base . '-' . $key . ($i > 0 ? '-' . ($i + 1) : '') . '.xml';
                $children[$name] = $xml;
                $locs[] = $childLoc($name);
            }
        }

        if (!$children) {
            throw new \RuntimeException('No URLs to publish: every feature is disabled, unavailable or excluded.');
        }

        return [
            'files'   => [$indexName => $this->builder->index($locs)] + $children,
            'counts'  => $counts,
            'skipped' => $skipped,
        ];
    }
}
