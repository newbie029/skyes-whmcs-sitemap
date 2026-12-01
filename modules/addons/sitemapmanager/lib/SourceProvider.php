<?php
// SPDX-License-Identifier: GPL-3.0-or-later

namespace SitemapManager;

interface SourceProvider
{
    /** Reason key when WHMCS itself has this feature switched off, else null. */
    public function unavailableReason(string $feature): ?string;

    /**
     * Items of one feature. Each item: type, id, label, loc, optional lastmod/priority/changefreq.
     * Must throw on any data or routing error: a partial sitemap is worse than the previous one.
     *
     * @param array<string,bool> $options sub-toggles from Features::subOptions()
     * @return iterable<array{type:string,id:string|int,label:string,loc:string,lastmod?:mixed,priority?:?string,changefreq?:?string}>
     */
    public function items(string $feature, array $options): iterable;
}
