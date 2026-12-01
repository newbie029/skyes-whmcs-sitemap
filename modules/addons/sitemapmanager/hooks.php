<?php
// SPDX-License-Identifier: GPL-3.0-or-later

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/lib/autoload.php';

// PRD F-16: full regeneration once a day.
add_hook('DailyCronJob', 1, function () {
    \SitemapManager\Runner::run('cron');
});
