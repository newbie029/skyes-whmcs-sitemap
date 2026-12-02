# Changelog

All notable changes follow [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and [Semantic Versioning](https://semver.org/).

## [Unreleased]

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
