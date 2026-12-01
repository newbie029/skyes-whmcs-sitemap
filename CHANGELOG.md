# Changelog

All notable changes follow [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and [Semantic Versioning](https://semver.org/).

## [Unreleased]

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
