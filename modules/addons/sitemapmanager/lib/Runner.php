<?php
// SPDX-License-Identifier: GPL-3.0-or-later

namespace SitemapManager;

use WHMCS\Config\Setting;
use WHMCS\Database\Capsule;

/**
 * Runs a generation (cron or admin button) and serves cached sitemaps (dynamic mode).
 */
final class Runner
{
    public const MODULE = 'sitemapmanager';
    public const VERSION = '1.1.0';

    public static function systemUrl(): string
    {
        return rtrim((string) Setting::getValue('SystemURL'), '/') . '/'; // VERIFY setting name
    }

    public static function rootDir(): string
    {
        return defined('ROOTDIR') ? ROOTDIR : dirname(__DIR__, 4);
    }

    /** @param array<string,string> $settings */
    public static function indexName(array $settings): string
    {
        $name = $settings['static_filename'] ?? '';
        return preg_match(StaticWriter::NAME, $name) ? $name : 'sitemap.xml';
    }

    public static function dynamicUrl(string $file): string
    {
        return self::systemUrl() . 'index.php?m=' . self::MODULE . '&file=' . rawurlencode($file);
    }

    /** URLs a robots.txt "Sitemap:" line may point to for the current mode. */
    public static function publicUrls(array $settings): array
    {
        $index = self::indexName($settings);
        $pretty = self::systemUrl() . $index;
        return ($settings['effective_mode'] ?? $settings['mode'] ?? 'static') === 'static'
            ? [$pretty]
            : [self::dynamicUrl($index), $pretty];
    }

    /** @return array{status:string,error?:string} status: success|failed|busy */
    public static function run(string $trigger): array
    {
        // MySQL named lock: needs no writable folder, works across web servers, freed if the connection drops.
        // Lock names are server-wide, so the database name keeps two WHMCS installs on one MySQL server apart.
        $lockName = 'sitemapmanager:' . md5(Capsule::connection()->getDatabaseName());
        $got = Capsule::selectOne('SELECT GET_LOCK(?, 0) AS l', [$lockName]);
        if ((int) ($got->l ?? 0) !== 1) {
            return ['status' => 'busy'];
        }
        $start = microtime(true);
        $counts = [];
        try {
            $settings = Store::settings();
            $previous = json_decode($settings['static_files'] ?? '[]', true) ?: [];
            $mode = ($settings['mode'] ?? 'static') === 'dynamic' ? 'dynamic' : 'static';
            $warning = null;
            if ($mode === 'static' && !StaticWriter::canWrite(self::rootDir())) {
                $mode = 'dynamic';
                $warning = 'warn_static_not_writable';
            }
            $sys = self::systemUrl();
            $childLoc = $mode === 'static'
                ? fn (string $f): string => $sys . $f
                : fn (string $f): string => self::dynamicUrl($f);

            $generator = new Generator(new WhmcsSources($sys, Store::customRows()), new SitemapBuilder());
            $result = $generator->run(
                $settings,
                new UrlFilter(Store::excludedKeys(), Store::patterns(), (string) parse_url($sys, PHP_URL_PATH)),
                $childLoc,
                self::indexName($settings),
            );
            $counts = $result['counts'];

            $warnings = array_filter([$warning, StaticWriter::publish(
                self::rootDir(),
                $mode,
                $result['files'],
                $previous,
                fn (array $owned) => Store::saveSettings(['static_files' => json_encode($owned)]),
            )]);
            Store::replaceCache($result['files']);
            $settings['effective_mode'] = $mode;
            $public = self::publicUrls($settings);

            // Optional: keep our "Sitemap:" line in robots.txt. A failure here only warns; the sitemap is already published.
            $robots = [];
            if (($settings['robots_auto'] ?? '0') === '1') {
                try {
                    $path = Robots::path(self::rootDir(), $sys) ?? throw new \RuntimeException('robots.txt location unknown');
                    // No file but the domain still serves a robots.txt (e.g. WordPress builds one): creating a file would replace it.
                    if (!is_file($path) && self::robotsStatus($public) !== 'absent') {
                        throw new \RuntimeException('robots.txt is served by another application');
                    }
                    $current = Robots::read($path);
                    $new = Robots::withSitemap($current, $public[0], $settings['robots_added'] ?? '');
                    if ($new !== $current) {
                        Robots::save($path, $new);
                    }
                    $robots = ['robots_added' => $public[0]];
                } catch (\RuntimeException) {
                    $warnings[] = 'warn_robots_not_writable';
                }
            }

            Store::saveSettings([
                'effective_mode' => $mode,
                'warning'        => implode(',', $warnings), // comma-separated lang keys
                'skipped'        => json_encode($result['skipped']),
                'robots_status'  => self::robotsStatus($public),
            ] + $robots);
            Store::log($trigger, 'success', self::ms($start), $counts, null);
            return ['status' => 'success'];
        } catch (\Throwable $e) {
            Store::log($trigger, 'failed', self::ms($start), $counts, $e->getMessage());
            return ['status' => 'failed', 'error' => $e->getMessage()];
        } finally {
            Capsule::selectOne('SELECT RELEASE_LOCK(?)', [$lockName]);
        }
    }

    /** Dynamic mode endpoint: index.php?m=sitemapmanager&file=<name>. The name is only ever a cache key. */
    public static function serve(?string $file): never
    {
        $file = is_string($file) && $file !== '' ? $file : self::indexName(Store::settings());
        $row = preg_match(StaticWriter::NAME, $file) ? Store::cached($file) : null;
        if ($row === null) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=UTF-8');
            echo 'Not found';
            exit;
        }
        header('Content-Type: application/xml; charset=UTF-8');
        header('Last-Modified: ' . gmdate('D, d M Y H:i:s', (int) strtotime($row->generated_at)) . ' GMT');
        echo $row->content;
        exit;
    }

    /**
     * PRD F-23: does the domain's robots.txt list the sitemap?
     * @param list<string> $urls acceptable sitemap URLs
     * @return string ok|missing|absent|unreachable
     */
    public static function robotsStatus(array $urls): string
    {
        $u = parse_url(self::systemUrl());
        $robots = $u['scheme'] . '://' . $u['host'] . (isset($u['port']) ? ':' . $u['port'] : '') . '/robots.txt';
        if (!function_exists('curl_init')) {
            return 'unreachable';
        }
        $ch = curl_init($robots);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3]);
        $body = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if (!is_string($body) || $code !== 200) {
            return $code === 404 ? 'absent' : 'unreachable';
        }
        return Robots::listsSitemap($body, $urls) ? 'ok' : 'missing';
    }

    private static function ms(float $start): int
    {
        return (int) round((microtime(true) - $start) * 1000);
    }
}
