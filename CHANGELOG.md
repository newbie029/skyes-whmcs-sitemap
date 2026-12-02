# Changelog

All notable changes follow [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and [Semantic Versioning](https://semver.org/).

## [Unreleased]

## [1.1.0] - 2026-12-03

### Added

- robots.txt tab: edit the domain's robots.txt from the admin page, and optionally keep the sitemap line in it automatically (on save and on every generation).
- The module version is shown on the admin page.

### Changed

- The dashboard says when robots.txt does not exist at all, instead of "does not list the sitemap".

## [1.0.2] - 2026-12-03

### Fixed

- Product URLs (`/store/<group>/<product>`) are no longer listed: in WHMCS 9 they add the product to the cart and redirect, so they are not indexable pages. The "Product pages" option is removed; product group pages stay.
- `contact.php` is left out when a contact form department is set, because WHMCS then redirects it to the ticket form.

## [1.0.1] - 2026-12-02

### Fixed

- Priorities with more than two decimals (e.g. `0.125`) are rejected instead of breaking the custom URL save.
- Exclusion patterns like `/store/legacy/*` now match when WHMCS lives in a subfolder.
- Announcements with an empty `updated_at` use their publish date as lastmod.
- The dashboard shows every warning from a run, not only the last one.
- The custom URL help text explains how to write a comma inside a URL (`%2C`).

## [1.0.0] - 2026-12-01

### Added

- Sitemap index with one child sitemap per feature, split at 50,000 URLs or 50 MB.
- Feature toggles: home & contact, store, domains, announcements, knowledgebase, server status, downloads, custom URLs.
- Per-item exclusions and wildcard URL patterns.
- Custom URLs with optional priority and changefreq.
- Static mode (atomic file writes) and dynamic mode (served from the database), with automatic fallback.
- Daily regeneration through `DailyCronJob`, plus a "Generate now" button.
- robots.txt check, run log of the last 30 generations.
- English and Indonesian admin translations.
