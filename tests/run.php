<?php
// SPDX-License-Identifier: GPL-3.0-or-later
// Dependency-free tests for the WHMCS-independent core. Run: php tests/run.php

declare(strict_types=1);

$lib = __DIR__ . '/../modules/addons/sitemapmanager/lib';
require $lib . '/autoload.php';

use SitemapManager\CustomUrls;
use SitemapManager\Features;
use SitemapManager\Generator;
use SitemapManager\Robots;
use SitemapManager\SitemapBuilder;
use SitemapManager\SourceProvider;
use SitemapManager\StaticWriter;
use SitemapManager\UrlFilter;

$failures = 0;
$tests = 0;
function check(bool $ok, string $what): void
{
    global $failures, $tests;
    $tests++;
    if (!$ok) {
        $failures++;
        echo "FAIL: $what\n";
    }
}

/** Well-formed, right root + namespace, and valid against the official sitemaps.org XSD (tests/fixtures). */
function wellFormed(string $xml, string $root, bool $quiet = false): bool
{
    $doc = new DOMDocument();
    if (!@$doc->loadXML($xml) || $doc->documentElement->localName !== $root
        || $doc->documentElement->namespaceURI !== SitemapBuilder::NS) {
        return false;
    }
    $xsd = __DIR__ . '/fixtures/' . ($root === 'urlset' ? 'sitemap.xsd' : 'siteindex.xsd');
    libxml_use_internal_errors(true);
    $valid = $doc->schemaValidate($xsd);
    foreach ($quiet ? [] : libxml_get_errors() as $e) {
        echo '  XSD: ' . trim($e->message) . "\n";
    }
    libxml_clear_errors();
    return $valid;
}

final class FakeSource implements SourceProvider
{
    public array $data = [];
    public array $unavailable = [];
    public ?string $throwFor = null;
    public array $optionsSeen = [];

    public function unavailableReason(string $feature): ?string
    {
        return $this->unavailable[$feature] ?? null;
    }

    public function items(string $feature, array $options): iterable
    {
        $this->optionsSeen = $options;
        if ($feature === $this->throwFor) {
            throw new RuntimeException("boom $feature");
        }
        return $this->data[$feature] ?? [];
    }
}

$base = 'https://example.com/billing/';

// --- Features
$f = Features::resolve([]);
check($f['home']['enabled'] && !$f['serverstatus']['enabled'] && !$f['downloads']['enabled'], 'feature defaults');
$f = Features::resolve(['feature.home' => '0', 'feature.downloads' => '1', 'priority.home' => '2', 'changefreq.home' => 'bogus']);
check(!$f['home']['enabled'] && $f['downloads']['enabled'], 'feature toggles from settings');
check($f['home']['priority'] === '1.0' && $f['home']['changefreq'] === 'weekly', 'invalid priority/changefreq fall back to defaults');
check(Features::subOptions(['sub.announcements_items' => '0'])['announcements_items'] === false, 'sub-toggle off');

// --- SitemapBuilder
$b = new SitemapBuilder();
$sets = $b->urlsets([['loc' => $base . 'a?x=1&y=2', 'lastmod' => '2026-03-04 10:00:00', 'priority' => '0.5', 'changefreq' => 'weekly']]);
check(count($sets) === 1 && wellFormed($sets[0], 'urlset'), 'urlset well-formed');
check(str_contains($sets[0], 'a?x=1&amp;y=2'), 'loc ampersand escaped');
check(str_contains($sets[0], '<lastmod>2026-03-04T10:00:00'), 'lastmod W3C');
check(str_contains($sets[0], '<priority>0.5</priority>') && str_contains($sets[0], '<changefreq>weekly</changefreq>'), 'priority + changefreq');
$sets = $b->urlsets([['loc' => $base, 'lastmod' => '0000-00-00 00:00:00', 'priority' => '7', 'changefreq' => 'sometimes']]);
check(!str_contains($sets[0], 'lastmod') && !str_contains($sets[0], 'priority') && !str_contains($sets[0], 'changefreq'), 'invalid optional fields dropped');
$sets = $b->urlsets([['loc' => $base . 'x', 'priority' => '0.85'], ['loc' => $base . 'y', 'priority' => '1e-1'], ['loc' => $base . 'z', 'priority' => 1]]);
check(str_contains($sets[0], '<priority>0.85</priority>') && !str_contains($sets[0], '1e-1') && str_contains($sets[0], '<priority>1</priority>'),
    'priority written as given, exponent form rejected');
check(wellFormed($sets[0], 'urlset'), 'priority output valid against XSD');
check(SitemapBuilder::validPriority('1.00') && !SitemapBuilder::validPriority('0.125') && !SitemapBuilder::validPriority('1.000'),
    'priority fits the 4-character custom URL column');
check(SitemapBuilder::w3c('not a date') === null && SitemapBuilder::w3c('') === null && SitemapBuilder::w3c(null) === null, 'w3c rejects junk');
check($b->urlsets([]) === [], 'no urls, no files');

$small = new SitemapBuilder(2);
$urls = array_map(fn ($i) => ['loc' => $base . "p$i"], range(1, 5));
check(count($small->urlsets($urls)) === 3, 'split by url count');
$tiny = new SitemapBuilder(50000, 400);
$parts = $tiny->urlsets($urls);
check(count($parts) > 1 && max(array_map('strlen', $parts)) <= 400, 'split by byte size');
check(wellFormed($b->index([$base . 'sitemap-home.xml']), 'sitemapindex'), 'index well-formed');

// --- UrlFilter
$filter = new UrlFilter(['product:5'], ['/billing/store/legacy/*', 'https://example.com/billing/contact.php']);
check($filter->excludes(['type' => 'product', 'id' => 5, 'loc' => $base . 'x']), 'exclude by key');
check(!$filter->excludes(['type' => 'product', 'id' => 6, 'loc' => $base . 'x']), 'other key kept');
check($filter->excludes(['loc' => $base . 'store/legacy/old-plan']), 'exclude by path wildcard');
check($filter->excludes(['loc' => $base . 'contact.php']), 'exclude by full URL');
check(!$filter->excludes(['loc' => $base . 'store/new']), 'non-matching kept');
$sub = new UrlFilter([], ['/store/legacy/*'], '/billing/');
check($sub->excludes(['loc' => $base . 'store/legacy/old-plan']), 'pattern relative to the WHMCS folder matches');
check(!$sub->excludes(['loc' => $base . 'store/new']), 'relative pattern keeps non-matching URLs');

// --- CustomUrls
[$rows, $errors] = CustomUrls::parse("# comment\n{$base}promo,0.9,weekly\n{$base}a\n\nhttps://evil.com/x\nftp://example.com/billing/f\n{$base}b,5\n{$base}c,,often\n{$base}has space", $base);
check(count($rows) === 2 && $rows[0]['priority'] === '0.9' && $rows[1]['priority'] === null, 'custom valid rows');
check(count($errors) === 5, 'custom invalid rows rejected: ' . implode(' | ', $errors));
check(!CustomUrls::validLoc('https://example.com/other/', $base), 'path outside System URL rejected');
check(!CustomUrls::validLoc('https://example.com/billingx/', $base), 'prefix trick rejected');
check(CustomUrls::format($rows) === "{$base}promo,0.9,weekly\n{$base}a", 'custom format round-trip');

// --- Generator
$src = new FakeSource();
$src->data = [
    'home'  => [['type' => 'page', 'id' => 'home', 'label' => 'Home', 'loc' => $base]],
    'store' => [
        ['type' => 'group', 'id' => 1, 'label' => 'G', 'loc' => $base . 'store/g'],
        ['type' => 'product', 'id' => 2, 'label' => 'P', 'loc' => $base . 'store/g/p', 'lastmod' => '2026-01-01'],
        ['type' => 'product', 'id' => 3, 'label' => 'Dup', 'loc' => $base . 'store/g'],
        ['type' => 'product', 'id' => 4, 'label' => 'Ex', 'loc' => $base . 'store/g/ex'],
    ],
    'domain'    => [['type' => 'page', 'id' => 'domain-pricing', 'label' => 'D', 'loc' => $base . 'domain/pricing']],
    'downloads' => [['type' => 'page', 'id' => 'downloads', 'label' => 'D', 'loc' => $base . 'download']],
];
$src->unavailable = ['domain' => 'reason_domain_disabled'];
$gen = new Generator($src, new SitemapBuilder());
$out = $gen->run(['feature.custom' => '1'], new UrlFilter(['product:4'], []), fn ($f) => $base . $f, 'sitemap.xml');
check(array_keys($out['files']) === ['sitemap.xml', 'sitemap-home.xml', 'sitemap-store.xml'], 'files: index + non-empty enabled features');
check($out['counts']['store'] === 2, 'store count after dedupe + exclusion');
check($out['skipped'] === ['domain' => 'reason_domain_disabled'], 'unavailable feature skipped with reason');
check(!isset($out['counts']['downloads']), 'disabled feature not queried');
check(str_contains($out['files']['sitemap.xml'], $base . 'sitemap-store.xml'), 'index lists child');
check(str_contains($out['files']['sitemap-store.xml'], '<priority>0.8</priority>'), 'feature default priority applied');
foreach ($out['files'] as $name => $xml) {
    check(wellFormed($xml, $name === 'sitemap.xml' ? 'sitemapindex' : 'urlset'), "well-formed $name");
}

$gen2 = new Generator($src, new SitemapBuilder(1));
$out2 = $gen2->run(['feature.store' => '1'], new UrlFilter([], []), fn ($f) => $base . $f, 'my-map.xml');
check(isset($out2['files']['my-map-store.xml'], $out2['files']['my-map-store-2.xml'], $out2['files']['my-map-store-3.xml']), 'split children named -2, -3');

$src->throwFor = 'store';
$threw = false;
try {
    $gen->run([], new UrlFilter([], []), fn ($f) => $f, 'sitemap.xml');
} catch (RuntimeException $e) {
    $threw = str_contains($e->getMessage(), 'boom store');
}
check($threw, 'source error aborts the run');

$src->throwFor = null;
$threw = false;
try {
    $gen->run(['feature.home' => '0', 'feature.store' => '0', 'feature.announcements' => '0', 'feature.knowledgebase' => '0', 'feature.custom' => '0'], new UrlFilter([], []), fn ($f) => $f, 'sitemap.xml');
} catch (RuntimeException) {
    $threw = true;
}
check($threw, 'nothing to publish aborts instead of writing an empty index');

// --- Performance target (PRD: 10,000 URLs in <= 10 s, <= 128 MB), core only
$src->data['store'] = (function () use ($base) {
    for ($i = 1; $i <= 10000; $i++) {
        yield ['type' => 'product', 'id' => $i, 'label' => "P$i", 'loc' => $base . "store/g/product-$i", 'lastmod' => '2026-05-01 12:00:00'];
    }
})();
$t = microtime(true);
$perf = (new Generator($src, new SitemapBuilder()))->run(['feature.home' => '0'], new UrlFilter(['product:7'], ['/billing/store/g/product-99*']), fn ($f) => $base . $f, 'sitemap.xml');
$secs = microtime(true) - $t;
check($perf['counts']['store'] === 10000 - 1 - 111, 'perf run count'); // product:7, plus product-99, -990..999, -9900..9999
check($secs < 10 && memory_get_peak_usage(true) < 128 * 1024 * 1024, sprintf('perf: %.2f s, %d MB peak', $secs, memory_get_peak_usage(true) >> 20));
check(wellFormed($perf['files']['sitemap-store.xml'], 'urlset'), 'perf output valid against XSD');
check(!wellFormed('<?xml version="1.0"?><urlset xmlns="' . SitemapBuilder::NS . '"><url><loc>x</loc><priority>2</priority></url></urlset>', 'urlset', true),
    'XSD check rejects an invalid sitemap');

// --- StaticWriter
$dir = sys_get_temp_dir() . '/smtest-' . bin2hex(random_bytes(4));
mkdir($dir);
StaticWriter::write($dir, ['sitemap.xml' => 'a', 'sitemap-home.xml' => 'b'], []);
check(file_get_contents("$dir/sitemap.xml") === 'a' && file_get_contents("$dir/sitemap-home.xml") === 'b', 'static write');
StaticWriter::write($dir, ['sitemap.xml' => 'c'], ['sitemap.xml', 'sitemap-home.xml']);
check(file_get_contents("$dir/sitemap.xml") === 'c' && !is_file("$dir/sitemap-home.xml"), 'overwrite own file, remove stale child');
file_put_contents("$dir/foreign.xml", 'main site');
$threw = false;
try {
    StaticWriter::write($dir, ['foreign.xml' => 'x'], ['sitemap.xml']);
} catch (RuntimeException) {
    $threw = true;
}
check($threw && file_get_contents("$dir/foreign.xml") === 'main site', 'never overwrite a file we did not create');
$threw = false;
try {
    StaticWriter::write($dir, ['../evil.xml' => 'x'], []);
} catch (RuntimeException) {
    $threw = true;
}
check($threw, 'path traversal refused');
$threw = false;
try {
    StaticWriter::check($dir, ['foreign.xml'], []);
} catch (RuntimeException) {
    $threw = true;
}
check($threw, 'check refuses foreign file before any write');
file_put_contents("$dir/sitemap-old.xml", 'stale');
check(StaticWriter::owned($dir, ['sitemap.xml'], ['sitemap.xml', 'sitemap-old.xml', 'sitemap-gone.xml']) === ['sitemap.xml', 'sitemap-old.xml'],
    'owned keeps stale files still on disk, drops missing ones');
check(StaticWriter::remove($dir, ['../foreign.xml', 'foreign.xml', 'sitemap-old.xml']) === [], 'remove reports nothing left');
check(!is_file("$dir/foreign.xml"), 'remove deletes only safe names');
check(glob("$dir/.*.tmp") === [], 'no temp files left');

// publish(): what Runner records as owned in each mode
$remembered = null;
$remember = function (array $owned) use (&$remembered) {
    $remembered = $owned;
};
check(StaticWriter::publish($dir, 'static', ['sitemap.xml' => 'd', 'sitemap-kb.xml' => 'e'], ['sitemap.xml'], $remember) === null
    && $remembered === ['sitemap.xml', 'sitemap-kb.xml'], 'publish static: records written files');
file_put_contents("$dir/foreign.xml", 'main site');
$remembered = 'untouched';
$threw = false;
try {
    StaticWriter::publish($dir, 'static', ['foreign.xml' => 'x'], [], $remember);
} catch (RuntimeException) {
    $threw = true;
}
check($threw && $remembered === 'untouched' && file_get_contents("$dir/foreign.xml") === 'main site',
    'publish static: refused foreign file is never recorded as ours');
check(StaticWriter::publish($dir, 'dynamic', [], ['sitemap.xml', 'sitemap-kb.xml'], $remember) === null
    && $remembered === [] && !is_file("$dir/sitemap.xml") && is_file("$dir/foreign.xml"), 'publish dynamic: removes only our old files');
array_map('unlink', glob("$dir/*"));
rmdir($dir);

// --- robots.txt
$map = "{$base}sitemap.xml";
check(Robots::listsSitemap("User-agent: *\nSitemap: $map\n", [$map]), 'robots lists sitemap');
check(!Robots::listsSitemap("User-agent: *\n# Sitemap: $map\n", [$map]), 'commented line ignored');
check(Robots::path('/var/www/html', 'https://example.com/') === '/var/www/html/robots.txt', 'robots path at domain root');
check(Robots::path('/var/www/html/billing/', $base) === '/var/www/html/robots.txt', 'robots path above a subfolder install');
check(Robots::path('/home/u/whmcs', $base) === null, 'robots path unknown when folder and URL path differ');
check(Robots::withSitemap('', $map) === "User-agent: *\nAllow: /\n\nSitemap: $map\n", 'empty robots gets allow-all plus sitemap');
$own = "User-agent: *\nDisallow: /private/\n";
check(Robots::withSitemap($own, $map) === $own . "\nSitemap: $map\n", 'sitemap appended, existing rules kept');
check(Robots::withSitemap($own . "Sitemap: $map\n", $map) === $own . "Sitemap: $map\n", 'already listed: unchanged');
$old = "{$base}index.php?m=sitemapmanager&file=sitemap.xml";
$moved = Robots::withSitemap($own . "Sitemap: $old\nSitemap: https://example.com/other.xml\n", $map, $old);
check(!str_contains($moved, $old) && str_contains($moved, 'other.xml') && str_contains($moved, "Sitemap: $map"), 'old own line replaced, foreign sitemap kept');
$dir = sys_get_temp_dir() . '/smrobots-' . bin2hex(random_bytes(4));
mkdir($dir);
Robots::save("$dir/robots.txt", 'x');
check(Robots::read("$dir/robots.txt") === 'x' && Robots::read("$dir/none.txt") === '' && glob("$dir/.*.tmp") === [], 'robots save + read');
unlink("$dir/robots.txt");
rmdir($dir);

// --- Language files: same keys, and every key the admin page uses exists
$load = function (string $file): array {
    $_ADDONLANG = [];
    require $file;
    return $_ADDONLANG;
};
$en = $load(__DIR__ . '/../modules/addons/sitemapmanager/lang/english.php');
$id = $load(__DIR__ . '/../modules/addons/sitemapmanager/lang/indonesian.php');
check(array_keys($en) == array_keys($id) && !array_diff_key($en, $id) && !array_diff_key($id, $en), 'english/indonesian keys match');
$admin = file_get_contents($lib . '/Admin.php');
preg_match_all("/->t\\('([a-z_]+)'\\)/", $admin, $m);
$needed = array_merge($m[1], ['reason_domain_disabled', 'warn_static_not_writable', 'warn_stale_static', 'warn_robots_not_writable',
    'robots_missing', 'robots_absent', 'robots_unreachable', 'robots_new', 'robots_virtual', 'mode_static', 'mode_dynamic', 'status_success', 'status_failed']);
foreach (array_keys(Features::ALL) as $k) {
    $needed[] = 'feature_' . $k;
}
foreach (array_keys(Features::SUB) as $k) {
    $needed[] = 'sub_' . $k;
}
foreach (['dashboard', 'sources', 'custom', 'robots', 'settings'] as $k) {
    $needed[] = 'tab_' . $k;
}
$missing = array_diff(array_unique($needed), array_keys($en));
check(!$missing, 'missing lang keys: ' . implode(', ', $missing));

echo $failures === 0 ? "OK ($tests checks)\n" : "$failures of $tests checks failed\n";
exit($failures === 0 ? 0 : 1);
