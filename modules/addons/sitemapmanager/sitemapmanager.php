<?php
// SPDX-License-Identifier: GPL-3.0-or-later

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/lib/autoload.php';

use SitemapManager\Admin;
use SitemapManager\Runner;
use SitemapManager\StaticWriter;
use SitemapManager\Store;

function sitemapmanager_config(): array
{
    return [
        'name'        => 'Sitemap Manager',
        'description' => 'Generates and serves sitemap.xml for public WHMCS pages.',
        'version'     => '1.0.0',
        'author'      => 'Sitemap Manager contributors',
        'language'    => 'english',
        'fields'      => [],
    ];
}

function sitemapmanager_activate(): array
{
    // VERIFY: 'Version' setting holds e.g. "9.0.1-release.1". Unknown version is allowed through.
    $version = (string) \WHMCS\Config\Setting::getValue('Version');
    if (preg_match('/^\d+(\.\d+)*/', $version, $m) && version_compare($m[0], '9.0.0', '<')) {
        return ['status' => 'error', 'description' => "Sitemap Manager requires WHMCS 9.0 or later (found $version)."];
    }
    try {
        Store::install();
        if (!array_key_exists('mode', Store::settings())) {
            Store::saveSettings(['mode' => StaticWriter::canWrite(Runner::rootDir()) ? 'static' : 'dynamic']);
        }
    } catch (\Throwable $e) {
        return ['status' => 'error', 'description' => 'Sitemap Manager could not create its tables: ' . $e->getMessage()];
    }
    return ['status' => 'success', 'description' => 'Sitemap Manager activated. Open Addons > Sitemap Manager and press "Generate now".'];
}

function sitemapmanager_deactivate(): array
{
    try {
        $settings = Store::settings();
        if (($settings['purge_on_deactivate'] ?? '0') === '1') {
            StaticWriter::remove(Runner::rootDir(), json_decode($settings['static_files'] ?? '[]', true) ?: []);
            Store::uninstall();
        }
    } catch (\Throwable $e) {
        return ['status' => 'error', 'description' => 'Sitemap Manager could not remove its data: ' . $e->getMessage()];
    }
    return ['status' => 'success', 'description' => 'Sitemap Manager deactivated.'];
}

function sitemapmanager_upgrade($vars): void
{
    Store::install();
}

function sitemapmanager_output($vars): void
{
    echo (new Admin($vars))->handle();
}

function sitemapmanager_clientarea($vars): void
{
    Runner::serve($_GET['file'] ?? null);
}
