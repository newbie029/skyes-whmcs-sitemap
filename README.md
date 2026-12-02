# Sitemap Manager for WHMCS

Generates and serves `sitemap.xml` for the public pages of a WHMCS 9.x installation: home and contact, store product groups, domain pages, announcements, knowledgebase, server status, downloads, and your own custom URLs.

Free and open source under GPL-3.0-or-later. No licence key, no encoded files, no phone-home.

## Requirements

- WHMCS 9.0 or later (activation is refused on older versions)
- The PHP version WHMCS 9.x requires
- The WHMCS daily cron running (`DailyCronJob` regenerates the sitemap)

## Install

1. Download the release zip and copy `modules/addons/sitemapmanager/` into your WHMCS folder.
2. In WHMCS go to **System Settings > Addon Modules**, activate **Sitemap Manager** and grant access to the admin roles that need it.
3. Open **Addons > Sitemap Manager** and press **Generate now**.
4. Add the line shown on the dashboard to your domain's `robots.txt` (or let the module do it, see [robots.txt](#robotstxt)), for example:

   ```
   Sitemap: https://example.com/billing/sitemap.xml
   ```

5. Submit the sitemap URL in Google Search Console and Bing Webmaster Tools.

## Serving modes

| Mode | How it works | When to use |
| --- | --- | --- |
| Static (default) | Files are written atomically into the WHMCS folder: `sitemap.xml` plus `sitemap-<feature>.xml` | The WHMCS folder is writable by PHP |
| Dynamic | Files are kept in the database and served at `index.php?m=sitemapmanager&file=sitemap.xml` | The folder is not writable, or you prefer no files on disk |

If static mode cannot write, the module falls back to dynamic mode and says so on the dashboard. It never overwrites a file it did not create, such as your main site's `sitemap.xml`; choose another file name in **Settings** instead.

For a short URL in dynamic mode, copy the Apache or Nginx rewrite rule shown in **Settings**.

## What goes in the sitemap

Each feature can be switched on or off in **Sources**:

| Feature | Default |
| --- | --- |
| Home & contact | On |
| Store (product groups) | On |
| Domains (register, transfer, pricing) | On, off automatically when both are disabled in WHMCS |
| Announcements (index, optionally each post) | On |
| Knowledgebase (categories, optionally articles) | On |
| Server status | Off |
| Downloads | Off |
| Custom URLs | On |

Hidden product groups, hidden KB categories, private KB articles, unpublished announcements and translations are never included. Single items can be excluded in **Sources**, and URL patterns with `*` wildcards in **Custom URLs & exclusions**.

## robots.txt

The **robots.txt** tab edits your domain's `robots.txt`, also when it does not exist yet. With WHMCS in a subfolder (`/billing/`) that is the file in the parent folder.

Tick **Add the sitemap line automatically** and the module keeps a `Sitemap:` line for the current sitemap URL in it: on save and on every generation. When the sitemap URL changes (other file name or serving mode), the line it added before is replaced. Other lines are never touched. Automatic mode only creates a new file when the domain answers 404 for `/robots.txt`, so a robots.txt that another application serves without a file (for example WordPress) is never replaced.

## Development

The code is split in two:

- `lib/WhmcsSources.php`, `lib/Store.php`, `lib/Runner.php`, `lib/Admin.php` talk to WHMCS. Every table, column and route assumption is marked `VERIFY`.
- Everything else (`Features`, `Generator`, `SitemapBuilder`, `UrlFilter`, `CustomUrls`, `StaticWriter`, `Robots`) is plain PHP and covered by tests.

Run the tests:

```
php tests/run.php
```

See [CONTRIBUTING.md](CONTRIBUTING.md) to add a feature source or a translation.

## Licence

GPL-3.0-or-later. See [LICENSE](LICENSE).
