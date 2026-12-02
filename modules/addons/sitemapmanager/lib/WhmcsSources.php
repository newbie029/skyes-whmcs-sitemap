<?php
// SPDX-License-Identifier: GPL-3.0-or-later

namespace SitemapManager;

use WHMCS\Config\Setting;
use WHMCS\Database\Capsule;

/**
 * The ONLY place that knows WHMCS table names, column encodings and route names.
 * Every assumption is tagged VERIFY: check each one against a real WHMCS 9.x install.
 */
final class WhmcsSources implements SourceProvider
{
    /** @param list<array{loc:string,priority:?string,changefreq:?string}> $customRows */
    public function __construct(
        private string $systemUrl,
        private array $customRows,
    ) {
    }

    public function unavailableReason(string $feature): ?string
    {
        if ($feature === 'domain' && !$this->allowRegister() && !$this->allowTransfer()) {
            return 'reason_domain_disabled';
        }
        return null;
    }

    public function items(string $feature, array $options): iterable
    {
        return match ($feature) {
            'home'          => $this->home(),
            'store'         => $this->store($options['store_products'] ?? true),
            'domain'        => $this->domain(),
            'announcements' => $this->announcements($options['announcements_items'] ?? true),
            'knowledgebase' => $this->knowledgebase($options['knowledgebase_articles'] ?? true),
            'serverstatus'  => [$this->page('serverstatus', 'Server status', $this->systemUrl . 'serverstatus.php')], // VERIFY: legacy file still served in 9.x
            'downloads'     => $this->downloads(),
            'custom'        => $this->custom(),
            default         => throw new \InvalidArgumentException("Unknown feature: $feature"),
        };
    }

    private function home(): array
    {
        return [
            $this->page('home', 'Home', $this->systemUrl),
            $this->page('contact', 'Contact', $this->systemUrl . 'contact.php'), // VERIFY: contact.php in 9.x
        ];
    }

    private function store(bool $withProducts): \Generator
    {
        // VERIFY: tblproductgroups.hidden is 0/1, slug column exists.
        $groups = Capsule::table('tblproductgroups')->where('hidden', 0)->orderBy('order')->get(['id', 'name', 'slug']);
        foreach ($groups as $g) {
            yield [
                'type' => 'group', 'id' => $g->id, 'label' => $g->name,
                'loc'  => $this->route('store-product-group', $g->slug), // VERIFY route name + args
            ];
        }
        if (!$withProducts) {
            return;
        }
        // VERIFY: product slugs live in tblproducts_slugs (product_id, group_slug, slug, active);
        // tblproducts.hidden / retired are 0/1; tblproducts.updated_at exists.
        $products = Capsule::table('tblproducts as p')
            ->join('tblproducts_slugs as s', 's.product_id', '=', 'p.id')
            ->join('tblproductgroups as g', 'g.id', '=', 'p.gid')
            ->where('s.active', 1)
            ->where('p.hidden', 0)
            ->where('p.retired', 0)
            ->where('g.hidden', 0)
            ->orderBy('p.id')
            ->get(['p.id', 'p.name', 'p.updated_at', 's.group_slug', 's.slug']);
        $done = [];
        foreach ($products as $p) {
            if (isset($done[$p->id])) {
                continue;
            }
            $done[$p->id] = true;
            yield [
                'type' => 'product', 'id' => $p->id, 'label' => $p->name, 'lastmod' => $p->updated_at,
                'loc'  => $this->route('store-product-product', $p->group_slug, $p->slug), // VERIFY route name + args
            ];
        }
    }

    private function domain(): array
    {
        $items = [];
        // VERIFY: cart.php domain entry points in 9.x.
        if ($this->allowRegister()) {
            $items[] = $this->page('domain-register', 'Register domain', $this->systemUrl . 'cart.php?a=add&domain=register');
        }
        if ($this->allowTransfer()) {
            $items[] = $this->page('domain-transfer', 'Transfer domain', $this->systemUrl . 'cart.php?a=add&domain=transfer');
        }
        $items[] = $this->page('domain-pricing', 'Domain pricing', $this->route('domain-pricing')); // VERIFY route name
        return $items;
    }

    private function announcements(bool $withItems): \Generator
    {
        yield $this->page('announcements', 'Announcements', $this->route('announcement-index')); // VERIFY
        if (!$withItems) {
            return;
        }
        // VERIFY: published is 0/1; parentid = 0 for originals (non-zero = translation); updated_at exists.
        $rows = Capsule::table('tblannouncements')
            ->where('published', 1)
            ->where('parentid', 0)
            ->orderBy('date', 'desc')
            ->get(['id', 'title', 'date', 'updated_at']);
        foreach ($rows as $a) {
            yield [
                'type' => 'announcement', 'id' => $a->id, 'label' => $a->title,
                'lastmod' => SitemapBuilder::w3c($a->updated_at) !== null ? $a->updated_at : $a->date, // zero dates fall back too
                'loc'  => $this->route('announcement-view', $a->id, $this->slug($a->title)), // VERIFY
            ];
        }
    }

    private function knowledgebase(bool $withArticles): \Generator
    {
        yield $this->page('knowledgebase', 'Knowledgebase', $this->route('knowledgebase-index')); // VERIFY
        // VERIFY: hidden is 'on' when hidden; catid = 0 for originals (non-zero = translation).
        $cats = Capsule::table('tblknowledgebasecats')
            ->where('catid', 0)
            ->where(fn ($q) => self::notOn($q, 'hidden'))
            ->orderBy('name')
            ->get(['id', 'name']);
        foreach ($cats as $c) {
            yield [
                'type' => 'kbcat', 'id' => $c->id, 'label' => $c->name,
                'loc'  => $this->route('knowledgebase-category-view', $c->id, $this->slug($c->name)), // VERIFY
            ];
        }
        if (!$withArticles) {
            return;
        }
        // VERIFY: private is 'on' when private; parentid = 0 for originals; links in tblknowledgebaselinks.
        $articles = Capsule::table('tblknowledgebase as a')
            ->where('a.parentid', 0)
            ->where(fn ($q) => self::notOn($q, 'a.private'))
            ->whereExists(function ($q) {
                $q->select(Capsule::raw(1))
                    ->from('tblknowledgebaselinks as l')
                    ->join('tblknowledgebasecats as c', 'c.id', '=', 'l.categoryid')
                    ->whereColumn('l.articleid', 'a.id')
                    ->where(fn ($w) => self::notOn($w, 'c.hidden'));
            })
            ->orderBy('a.id')
            ->get(['a.id', 'a.title']);
        foreach ($articles as $a) {
            yield [
                'type' => 'kbarticle', 'id' => $a->id, 'label' => $a->title,
                'loc'  => $this->route('knowledgebase-article-view', $a->id, $this->slug($a->title)), // VERIFY
            ];
        }
    }

    private function downloads(): \Generator
    {
        yield $this->page('downloads', 'Downloads', $this->route('download-index')); // VERIFY
        // VERIFY: tbldownloadcats.hidden is 'on' when hidden.
        $cats = Capsule::table('tbldownloadcats')->where(fn ($q) => self::notOn($q, 'hidden'))->orderBy('name')->get(['id', 'name']);
        foreach ($cats as $c) {
            yield [
                'type' => 'downloadcat', 'id' => $c->id, 'label' => $c->name,
                'loc'  => $this->route('download-by-cat', $c->id, $this->slug($c->name)), // VERIFY
            ];
        }
    }

    private function custom(): array
    {
        $items = [];
        foreach ($this->customRows as $i => $r) {
            $items[] = ['type' => 'custom', 'id' => $i, 'label' => $r['loc']] + $r;
        }
        return $items;
    }

    private function page(string $id, string $label, string $loc): array
    {
        return ['type' => 'page', 'id' => $id, 'label' => $label, 'loc' => $loc];
    }

    /** Full URL for a WHMCS named route, honouring the Friendly URLs setting (PRD F-10). Never hand-built. */
    private function route(string $name, mixed ...$args): string
    {
        // VERIFY: fqdnRoutePath()/routePath() helpers and their output shape in 9.x.
        if (function_exists('fqdnRoutePath')) {
            return (string) fqdnRoutePath($name, ...$args);
        }
        if (function_exists('routePath')) {
            $path = (string) routePath($name, ...$args);
            if (preg_match('#^https?://#i', $path)) {
                return $path;
            }
            $u = parse_url($this->systemUrl);
            return $u['scheme'] . '://' . $u['host'] . (isset($u['port']) ? ':' . $u['port'] : '') . '/' . ltrim($path, '/');
        }
        throw new \RuntimeException('WHMCS route helper (fqdnRoutePath/routePath) is not available.');
    }

    private function slug(string $text): string
    {
        // VERIFY: the helper WHMCS uses for announcement/KB/download URL slugs.
        if (!function_exists('getModRewriteFriendlyString')) {
            throw new \RuntimeException('WHMCS slug helper getModRewriteFriendlyString() is not available.');
        }
        return (string) getModRewriteFriendlyString($text);
    }

    private static function notOn($query, string $column)
    {
        return $query->whereNull($column)->orWhere($column, '!=', 'on');
    }

    private function allowRegister(): bool
    {
        return in_array(Setting::getValue('AllowRegister'), ['on', '1', 1, true], true); // VERIFY setting name/value
    }

    private function allowTransfer(): bool
    {
        return in_array(Setting::getValue('AllowTransfer'), ['on', '1', 1, true], true); // VERIFY setting name/value
    }
}
