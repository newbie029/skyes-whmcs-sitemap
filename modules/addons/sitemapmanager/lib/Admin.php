<?php
// SPDX-License-Identifier: GPL-3.0-or-later

namespace SitemapManager;

/**
 * Admin page (PRD "UI admin"): Dashboard, Sources, Custom URLs & exclusions, robots.txt, Settings.
 */
final class Admin
{
    private const TABS = ['dashboard', 'sources', 'custom', 'robots', 'settings'];
    /** Features whose items an admin can exclude one by one, and those item types. */
    private const ITEM_TYPES = [
        'store'         => ['group'],
        'announcements' => ['announcement'],
        'knowledgebase' => ['kbcat', 'kbarticle'],
        'downloads'     => ['downloadcat'],
    ];

    private array $lang;
    private string $link;
    /** Custom-URL form input to show again after a failed save. */
    private ?array $draft = null;

    public function __construct(array $vars)
    {
        $this->lang = $vars['_lang'] ?? [];
        $this->link = (string) ($vars['modulelink'] ?? 'addonmodules.php?module=' . Runner::MODULE);
    }

    public function handle(): string
    {
        $tab = in_array($_GET['tab'] ?? '', self::TABS, true) ? $_GET['tab'] : 'dashboard';
        $notice = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' ? $this->post((string) ($_POST['action'] ?? '')) : '';
        return $this->nav($tab) . $notice . match ($tab) {
            'sources'  => $this->sources(),
            'custom'   => $this->custom(),
            'robots'   => $this->robots(),
            'settings' => $this->settings(),
            default    => $this->dashboard(),
        };
    }

    private function post(string $action): string
    {
        // Fail closed: without WHMCS's CSRF check, nothing is saved. VERIFY: check_token() name/arg in 9.x.
        if (!function_exists('check_token')) {
            return $this->alert('danger', $this->t('csrf_unavailable'));
        }
        if (check_token('WHMCS.admin.default') === false) {
            return $this->alert('danger', $this->t('csrf_failed'));
        }

        switch ($action) {
            case 'generate':
                $r = Runner::run('admin');
                return match ($r['status']) {
                    'success' => $this->alert('success', $this->t('generate_ok')),
                    'busy'    => $this->alert('warning', $this->t('generate_busy')),
                    default   => $this->alert('danger', $this->t('generate_failed') . ' ' . self::e($r['error'] ?? '')),
                };

            case 'features':
                $save = [];
                foreach (array_keys(Features::ALL) as $key) {
                    $save['feature.' . $key] = isset($_POST['feature'][$key]) ? '1' : '0';
                    $p = trim((string) ($_POST['priority'][$key] ?? ''));
                    $f = (string) ($_POST['changefreq'][$key] ?? '');
                    $save['priority.' . $key] = SitemapBuilder::validPriority($p) ? $p : '';
                    $save['changefreq.' . $key] = in_array($f, SitemapBuilder::FREQS, true) ? $f : '';
                }
                foreach (array_keys(Features::SUB) as $key) {
                    $save['sub.' . $key] = isset($_POST['sub'][$key]) ? '1' : '0';
                }
                Store::saveSettings($save);
                return $this->alert('success', $this->t('saved'));

            case 'exclusions':
                // Only replace exclusions for item types that were listed; a list that failed to load keeps its exclusions.
                $types = array_values(array_intersect((array) ($_POST['shown'] ?? []), array_merge(...array_values(self::ITEM_TYPES))));
                $keys = array_values(array_filter(
                    (array) ($_POST['exclude'] ?? []),
                    fn ($k) => is_string($k) && preg_match('/^(' . implode('|', $types ?: ['-']) . '):\d+$/', $k),
                ));
                Store::saveExcludedKeys($keys, $types);
                return $this->alert('success', $this->t('saved'));

            case 'custom':
                [$rows, $errors] = CustomUrls::parse((string) ($_POST['custom_urls'] ?? ''), Runner::systemUrl());
                if ($errors) {
                    $this->draft = ['custom_urls' => (string) ($_POST['custom_urls'] ?? ''), 'patterns' => (string) ($_POST['patterns'] ?? '')];
                    return $this->alert('danger', $this->t('custom_invalid') . '<br>' . implode('<br>', array_map([self::class, 'e'], $errors)));
                }
                $patterns = [];
                foreach (preg_split('/\R/', (string) ($_POST['patterns'] ?? '')) as $p) {
                    $p = trim($p);
                    if ($p !== '' && strlen($p) <= 500) {
                        $patterns[] = $p;
                    }
                }
                Store::saveCustom($rows, $patterns);
                return $this->alert('success', $this->t('saved'));

            case 'robots':
                $path = Robots::path(Runner::rootDir(), Runner::systemUrl());
                if ($path === null) {
                    return $this->alert('danger', $this->t('robots_no_path'));
                }
                $s = Store::settings();
                $auto = isset($_POST['robots_auto']);
                $url = Runner::publicUrls($s)[0];
                $text = str_replace("\r\n", "\n", (string) ($_POST['robots'] ?? ''));
                if ($auto) {
                    $text = Robots::withSitemap($text, $url, $s['robots_added'] ?? '');
                }
                try {
                    if ($text !== '' || is_file($path)) {
                        Robots::save($path, $text);
                    }
                } catch (\RuntimeException $e) {
                    $this->draft = ['robots' => $text];
                    return $this->alert('danger', $this->t('robots_write_failed') . ' ' . self::e($e->getMessage()));
                }
                Store::saveSettings([
                    'robots_auto'   => $auto ? '1' : '0',
                    'robots_added'  => $auto ? $url : ($s['robots_added'] ?? ''),
                    'robots_status' => Runner::robotsStatus(Runner::publicUrls($s)),
                ]);
                return $this->alert('success', $this->t('saved'));

            case 'settings':
                $name = (string) ($_POST['static_filename'] ?? '');
                if (!preg_match(StaticWriter::NAME, $name)) {
                    return $this->alert('danger', $this->t('filename_invalid'));
                }
                Store::saveSettings([
                    'mode'                => ($_POST['mode'] ?? '') === 'dynamic' ? 'dynamic' : 'static',
                    'static_filename'     => $name,
                    'purge_on_deactivate' => isset($_POST['purge_on_deactivate']) ? '1' : '0',
                ]);
                return $this->alert('success', $this->t('saved') . ' ' . $this->t('regenerate_hint'));
        }
        return '';
    }

    private function dashboard(): string
    {
        $s = Store::settings();
        $logs = Store::logs(10);
        $last = $logs[0] ?? null;
        $mode = $s['effective_mode'] ?? ($s['mode'] ?? 'static');
        $urls = Runner::publicUrls($s);

        $h = '<table class="table table-condensed" style="max-width:900px">';
        $h .= $this->row($this->t('mode'), $this->t('mode_' . $mode));
        $h .= $this->row($this->t('sitemap_url'), implode('<br>', array_map(fn ($u) => '<a href="' . self::e($u) . '" target="_blank" rel="noopener">' . self::e($u) . '</a>', $urls)));
        if ($last) {
            $h .= $this->row($this->t('last_run'), self::e($last->started_at) . ' &middot; ' . $this->status($last->status) . ' &middot; ' . (int) $last->duration_ms . ' ms');
            $counts = json_decode((string) $last->counts, true) ?: [];
            $h .= $this->row($this->t('url_counts'), $counts ? implode('<br>', array_map(fn ($k, $n) => $this->t('feature_' . $k) . ': ' . (int) $n, array_keys($counts), $counts)) : '-');
        } else {
            $h .= $this->row($this->t('last_run'), $this->t('never'));
        }
        foreach (json_decode($s['skipped'] ?? '[]', true) ?: [] as $feature => $reason) {
            $h .= $this->row($this->t('feature_' . $feature), $this->t((string) $reason));
        }
        $h .= '</table>';

        foreach (array_filter(explode(',', $s['warning'] ?? '')) as $warning) {
            $h .= $this->alert('warning', $this->t($warning));
        }
        $robots = $s['robots_status'] ?? '';
        if ($robots !== '' && $robots !== 'ok') {
            $h .= $this->alert('warning', $this->t('robots_' . $robots) . '<br><code>Sitemap: ' . self::e($urls[0]) . '</code><br>'
                . '<a href="' . self::e($this->link . '&tab=robots') . '">' . $this->t('robots_tab_hint') . '</a>');
        }

        $h .= $this->form('generate', '<button type="submit" class="btn btn-primary">' . $this->t('generate_now') . '</button>');

        $h .= '<h3>' . $this->t('log') . '</h3><table class="table table-striped table-condensed"><thead><tr><th>'
            . $this->t('log_time') . '</th><th>' . $this->t('log_trigger') . '</th><th>' . $this->t('log_status') . '</th><th>ms</th><th>'
            . $this->t('log_error') . '</th></tr></thead><tbody>';
        foreach ($logs as $l) {
            $h .= '<tr><td>' . self::e($l->started_at) . '</td><td>' . self::e($l->trigger) . '</td><td>' . $this->status($l->status)
                . '</td><td>' . (int) $l->duration_ms . '</td><td>' . self::e($l->error ?? '') . '</td></tr>';
        }
        return $h . '</tbody></table>';
    }

    private function sources(): string
    {
        $s = Store::settings();
        $features = Features::resolve($s);
        $sub = Features::subOptions($s);
        $source = new WhmcsSources(Runner::systemUrl(), Store::customRows());

        $rows = '';
        foreach ($features as $key => $f) {
            $reason = $source->unavailableReason($key);
            $freq = '';
            foreach (SitemapBuilder::FREQS as $option) {
                $freq .= '<option value="' . $option . '"' . ($option === $f['changefreq'] ? ' selected' : '') . '>' . $option . '</option>';
            }
            $subs = '';
            foreach (array_keys(Features::SUB) as $subKey) {
                if (str_starts_with($subKey, $key . '_')) {
                    $subs .= '<label class="checkbox-inline"><input type="checkbox" name="sub[' . $subKey . ']" value="1"' . ($sub[$subKey] ? ' checked' : '') . '> ' . $this->t('sub_' . $subKey) . '</label>';
                }
            }
            $rows .= '<tr><td><label><input type="checkbox" name="feature[' . $key . ']" value="1"' . ($f['enabled'] ? ' checked' : '') . '> '
                . $this->t('feature_' . $key) . '</label>' . ($reason ? '<br><small class="text-warning">' . $this->t($reason) . '</small>' : '')
                . '</td><td><input type="text" class="form-control input-sm" style="width:70px" name="priority[' . $key . ']" value="' . self::e($f['priority']) . '"></td>'
                . '<td><select class="form-control input-sm" name="changefreq[' . $key . ']">' . $freq . '</select></td><td>' . $subs . '</td></tr>';
        }
        $h = '<p>' . $this->t('sources_intro') . '</p>' . $this->form('features',
            '<table class="table table-condensed"><thead><tr><th>' . $this->t('feature') . '</th><th>priority</th><th>changefreq</th><th>'
            . $this->t('include_items') . '</th></tr></thead><tbody>' . $rows . '</tbody></table>'
            . '<button type="submit" class="btn btn-primary">' . $this->t('save') . '</button>');

        // Per-item exclusions. shortcut: lists every item on one page; add search + paging if catalogs get large.
        $excluded = array_fill_keys(Store::excludedKeys(), true);
        $all = array_fill_keys(array_keys(Features::SUB), true);
        $lists = '';
        foreach (self::ITEM_TYPES as $key => $itemTypes) {
            try {
                $boxes = '';
                foreach ($source->items($key, $all) as $item) {
                    if (!in_array($item['type'], $itemTypes, true)) {
                        continue;
                    }
                    $k = $item['type'] . ':' . $item['id'];
                    $boxes .= '<div class="checkbox" style="margin:2px 0"><label><input type="checkbox" name="exclude[]" value="' . self::e($k) . '"'
                        . (isset($excluded[$k]) ? ' checked' : '') . '> ' . self::e($item['label']) . ' <small class="text-muted">' . self::e($item['loc']) . '</small></label></div>';
                }
                $boxes = $boxes ?: '<p class="text-muted">-</p>';
                foreach ($itemTypes as $type) {
                    $boxes .= '<input type="hidden" name="shown[]" value="' . $type . '">';
                }
            } catch (\Throwable $e) {
                $boxes = $this->alert('danger', self::e($e->getMessage()));
            }
            $lists .= '<details style="margin-bottom:8px"><summary><strong>' . $this->t('feature_' . $key) . '</strong></summary>' . $boxes . '</details>';
        }
        return $h . '<h3>' . $this->t('exclude_items') . '</h3><p>' . $this->t('exclude_intro') . '</p>'
            . $this->form('exclusions', $lists . '<button type="submit" class="btn btn-primary">' . $this->t('save') . '</button>');
    }

    private function custom(): string
    {
        $text = self::e($this->draft['custom_urls'] ?? CustomUrls::format(Store::customRows()));
        $patterns = self::e($this->draft['patterns'] ?? implode("\n", Store::patterns()));
        return $this->form('custom',
            '<h3>' . $this->t('custom_urls') . '</h3><p>' . $this->t('custom_intro') . ' <code>' . self::e(Runner::systemUrl()) . '</code></p>'
            . '<textarea class="form-control" name="custom_urls" rows="10" style="font-family:monospace">' . $text . '</textarea>'
            . '<h3>' . $this->t('patterns') . '</h3><p>' . $this->t('patterns_intro') . '</p>'
            . '<textarea class="form-control" name="patterns" rows="6" style="font-family:monospace">' . $patterns . '</textarea><br>'
            . '<button type="submit" class="btn btn-primary">' . $this->t('save') . '</button>');
    }

    private function robots(): string
    {
        $path = Robots::path(Runner::rootDir(), Runner::systemUrl());
        if ($path === null) {
            return $this->alert('warning', $this->t('robots_no_path'));
        }
        $s = Store::settings();
        $text = $this->draft['robots'] ?? Robots::read($path);
        $line = 'Sitemap: ' . Runner::publicUrls($s)[0];
        return $this->form('robots',
            '<p>' . $this->t('robots_intro') . ' <code>' . self::e($path) . '</code></p>'
            . (is_file($path) ? '' : '<p class="text-warning">' . $this->t(in_array($s['robots_status'] ?? '', ['', 'absent'], true) ? 'robots_new' : 'robots_virtual') . '</p>')
            . '<textarea class="form-control" name="robots" rows="12" style="font-family:monospace">' . self::e($text) . '</textarea>'
            . '<div class="checkbox"><label><input type="checkbox" name="robots_auto" value="1"' . (($s['robots_auto'] ?? '0') === '1' ? ' checked' : '') . '> '
            . $this->t('robots_auto') . ' <code>' . self::e($line) . '</code></label></div>'
            . '<button type="submit" class="btn btn-primary">' . $this->t('save') . '</button>');
    }

    private function settings(): string
    {
        $s = Store::settings();
        $mode = $s['mode'] ?? 'static';
        $name = Runner::indexName($s);
        $base = preg_quote(substr($name, 0, -4), '#');
        $path = rtrim((string) parse_url(Runner::systemUrl(), PHP_URL_PATH), '/') . '/';
        $apache = "RewriteEngine On\nRewriteCond %{REQUEST_FILENAME} !-f\nRewriteRule ^({$base}[a-z0-9-]*\\.xml)\$ index.php?m=" . Runner::MODULE . "&file=\$1 [L,QSA]";
        $nginx = "location ~ ^{$path}({$base}[a-z0-9-]*\\.xml)\$ {\n    try_files \$uri {$path}index.php?m=" . Runner::MODULE . "&file=\$1;\n}";

        return $this->form('settings',
            '<div class="form-group"><label>' . $this->t('mode') . '</label>'
            . '<div class="radio"><label><input type="radio" name="mode" value="static"' . ($mode === 'static' ? ' checked' : '') . '> ' . $this->t('mode_static') . ' &mdash; ' . $this->t('mode_static_help') . '</label></div>'
            . '<div class="radio"><label><input type="radio" name="mode" value="dynamic"' . ($mode === 'dynamic' ? ' checked' : '') . '> ' . $this->t('mode_dynamic') . ' &mdash; ' . $this->t('mode_dynamic_help') . '</label></div></div>'
            . '<div class="form-group"><label>' . $this->t('filename') . '</label><input type="text" class="form-control" style="max-width:300px" name="static_filename" value="' . self::e($name) . '"><p class="help-block">' . $this->t('filename_help') . '</p></div>'
            . '<div class="checkbox"><label><input type="checkbox" name="purge_on_deactivate" value="1"' . (($s['purge_on_deactivate'] ?? '0') === '1' ? ' checked' : '') . '> ' . $this->t('purge') . '</label></div>'
            . '<button type="submit" class="btn btn-primary">' . $this->t('save') . '</button>')
            . '<h3>' . $this->t('rewrite') . '</h3><p>' . $this->t('rewrite_intro') . '</p>'
            . '<p><strong>Apache (.htaccess)</strong></p><pre>' . self::e($apache) . '</pre>'
            . '<p><strong>Nginx</strong></p><pre>' . self::e($nginx) . '</pre>';
    }

    private function nav(string $active): string
    {
        $h = '<ul class="nav nav-tabs" style="margin-bottom:15px">';
        foreach (self::TABS as $tab) {
            $h .= '<li' . ($tab === $active ? ' class="active"' : '') . '><a href="' . self::e($this->link . '&tab=' . $tab) . '">' . $this->t('tab_' . $tab) . '</a></li>';
        }
        return $h . '<li class="pull-right"><span class="text-muted" style="display:block;padding:10px 15px">Sitemap Manager v' . Runner::VERSION . '</span></li></ul>';
    }

    private function form(string $action, string $body): string
    {
        $tab = in_array($_GET['tab'] ?? '', self::TABS, true) ? $_GET['tab'] : 'dashboard';
        // VERIFY: generate_token('plain') returns the raw admin CSRF token in 9.x.
        $token = function_exists('generate_token') ? '<input type="hidden" name="token" value="' . self::e(generate_token('plain')) . '">' : '';
        return '<form method="post" action="' . self::e($this->link . '&tab=' . $tab) . '">' . $token
            . '<input type="hidden" name="action" value="' . self::e($action) . '">' . $body . '</form>';
    }

    private function row(string $label, string $value): string
    {
        return '<tr><th style="width:220px">' . $label . '</th><td>' . $value . '</td></tr>';
    }

    private function status(string $status): string
    {
        $class = $status === 'success' ? 'success' : 'danger';
        return '<span class="label label-' . $class . '">' . $this->t('status_' . $status) . '</span>';
    }

    private function alert(string $type, string $html): string
    {
        return '<div class="alert alert-' . $type . '">' . $html . '</div>';
    }

    private function t(string $key): string
    {
        return self::e($this->lang[$key] ?? $key);
    }

    private static function e(mixed $s): string
    {
        return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    }
}
