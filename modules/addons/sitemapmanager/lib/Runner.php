<?php
// SPDX-License-Identifier: GPL-3.0-or-later

namespace SitemapManager;

use WHMCS\Config\Setting;

/**
 * Runs a generation (cron or admin button) and serves cached sitemaps (dynamic mode).
 */
final class Runner
{
    public const MODULE = 'sitemapmanager';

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
        $lock = @fopen(sys_get_temp_dir() . '/sitemapmanager-' . md5(self::rootDir()) . '.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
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
                new UrlFilter(Store::excludedKeys(), Store::patterns()),
                $childLoc,
                self::indexName($settings),
            );
            $counts = $result['counts'];

            if ($mode === 'static') {
                StaticWriter::check(self::rootDir(), array_keys($result['files']), $previous);
                try {
                    StaticWriter::write(self::rootDir(), $result['files'], $previous);
                } finally {
                    // Record ownership even if a later step fails, so the next run may overwrite these files.
                    $owned = StaticWriter::owned(self::rootDir(), array_keys($result['files']), $previous);
                    Store::saveSettings(['static_files' => json_encode($owned)]);
                }
            } else {
                // Stale static files would shadow the rewrite; keep owning any that could not be deleted.
                $left = StaticWriter::remove(self::rootDir(), $previous);
                Store::saveSettings(['static_files' => json_encode($left)]);
                if ($left) {
                    $warning = 'warn_stale_static';
                }
            }
            Store::replaceCache($result['files']);
            $settings['effective_mode'] = $mode;
            Store::saveSettings([
                'effective_mode' => $mode,
                'warning'        => $warning ?? '',
                'skipped'        => json_encode($result['skipped']),
                'robots_status'  => self::robotsStatus(self::publicUrls($settings)),
            ]);
            Store::log($trigger, 'success', self::ms($start), $counts, null);
            return ['status' => 'success'];
        } catch (\Throwable $e) {
            Store::log($trigger, 'failed', self::ms($start), $counts, $e->getMessage());
            return ['status' => 'failed', 'error' => $e->getMessage()];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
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
     * @return string ok|missing|unreachable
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
            return $code === 404 ? 'missing' : 'unreachable';
        }
        return self::robotsListsSitemap($body, $urls) ? 'ok' : 'missing';
    }

    /** @param list<string> $urls */
    public static function robotsListsSitemap(string $robots, array $urls): bool
    {
        preg_match_all('/^\s*sitemap\s*:\s*(\S+)/im', $robots, $m);
        return (bool) array_intersect($m[1], $urls);
    }

    private static function ms(float $start): int
    {
        return (int) round((microtime(true) - $start) * 1000);
    }
}
