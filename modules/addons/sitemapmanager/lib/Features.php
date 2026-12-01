<?php
// SPDX-License-Identifier: GPL-3.0-or-later

namespace SitemapManager;

/**
 * Feature toggles (PRD F-27). Settings keys: feature.<key>, priority.<key>, changefreq.<key>, sub.<key>.
 */
final class Features
{
    /** key => [enabled by default, default priority, default changefreq] */
    public const ALL = [
        'home'          => [true,  '1.0', 'weekly'],
        'store'         => [true,  '0.8', 'weekly'],
        'domain'        => [true,  '0.7', 'monthly'],
        'announcements' => [true,  '0.5', 'weekly'],
        'knowledgebase' => [true,  '0.6', 'monthly'],
        'serverstatus'  => [false, '0.3', 'daily'],
        'downloads'     => [false, '0.4', 'monthly'],
        'custom'        => [true,  '0.5', 'monthly'],
    ];

    /** Sub-toggles: include item pages, not only the index/group pages. */
    public const SUB = [
        'store_products'         => true,
        'announcements_items'    => true,
        'knowledgebase_articles' => true,
    ];

    /**
     * @param array<string,string> $settings
     * @return array<string,array{enabled:bool,priority:string,changefreq:string}>
     */
    public static function resolve(array $settings): array
    {
        $out = [];
        foreach (self::ALL as $key => [$default, $priority, $changefreq]) {
            $flag = $settings['feature.' . $key] ?? null;
            $p = $settings['priority.' . $key] ?? '';
            $f = $settings['changefreq.' . $key] ?? '';
            $out[$key] = [
                'enabled'    => $flag === null ? $default : $flag === '1',
                'priority'   => SitemapBuilder::validPriority($p) ? $p : $priority,
                'changefreq' => in_array($f, SitemapBuilder::FREQS, true) ? $f : $changefreq,
            ];
        }
        return $out;
    }

    /**
     * @param array<string,string> $settings
     * @return array<string,bool>
     */
    public static function subOptions(array $settings): array
    {
        $out = [];
        foreach (self::SUB as $key => $default) {
            $flag = $settings['sub.' . $key] ?? null;
            $out[$key] = $flag === null ? $default : $flag === '1';
        }
        return $out;
    }
}
