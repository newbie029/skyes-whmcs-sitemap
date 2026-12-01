# Contributing

Issues and pull requests are welcome. By contributing you agree that your work is licensed under GPL-3.0-or-later.

## Ground rules

- Target WHMCS 9.x only. Use Capsule and WHMCS helpers, never raw SQL with user input.
- Every PHP file starts with `// SPDX-License-Identifier: GPL-3.0-or-later`.
- Keep WHMCS-specific code in `WhmcsSources`, `Store`, `Runner` and `Admin`. Logic that can run without WHMCS goes in the plain classes and gets a check in `tests/run.php`.
- Build URLs only through the WHMCS route helpers in `WhmcsSources::route()`. Never hand-build a URL format.
- `php tests/run.php` and `php -l` on every file must pass.

## Adding a feature source

1. Add the key with its default state, priority and changefreq to `Features::ALL`.
2. Return its items from `WhmcsSources::items()`. Each item needs `type`, `id`, `label` and `loc`; `lastmod` is optional.
3. If WHMCS can switch the feature off, return a reason key from `WhmcsSources::unavailableReason()`.
4. Add `feature_<key>` (and any reason key) to every file in `lang/`.
5. If admins should exclude its items one by one, add the item type to `Admin::LISTABLE` and the feature to the list in `Admin::sources()`.

## Adding a translation

Copy `modules/addons/sitemapmanager/lang/english.php` to `<language>.php` using the WHMCS language name, and translate the values. Keys must stay identical; the tests check this for the bundled languages.

## Reporting security issues

See [SECURITY.md](SECURITY.md). Do not open a public issue.
