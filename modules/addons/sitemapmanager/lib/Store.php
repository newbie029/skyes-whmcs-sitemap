<?php
// SPDX-License-Identifier: GPL-3.0-or-later

namespace SitemapManager;

use WHMCS\Database\Capsule;

/**
 * Module tables (PRD section "Skema database"), via WHMCS Capsule only.
 */
final class Store
{
    public const SETTINGS = 'mod_sitemapmanager_settings';
    public const CUSTOM = 'mod_sitemapmanager_custom_urls';
    public const EXCLUSIONS = 'mod_sitemapmanager_exclusions';
    public const CACHE = 'mod_sitemapmanager_cache';
    public const LOG = 'mod_sitemapmanager_log';
    public const LOG_KEEP = 30;

    public static function install(): void
    {
        $schema = Capsule::schema();
        if (!$schema->hasTable(self::SETTINGS)) {
            $schema->create(self::SETTINGS, function ($t) {
                $t->string('key', 191)->primary();
                $t->text('value')->nullable();
            });
        }
        if (!$schema->hasTable(self::CUSTOM)) {
            $schema->create(self::CUSTOM, function ($t) {
                $t->increments('id');
                $t->text('loc');
                $t->string('priority', 4)->nullable();
                $t->string('changefreq', 16)->nullable();
            });
        }
        if (!$schema->hasTable(self::EXCLUSIONS)) {
            $schema->create(self::EXCLUSIONS, function ($t) {
                $t->increments('id');
                $t->string('type', 32);
                $t->string('ref_id', 64)->nullable();
                $t->text('pattern')->nullable();
            });
        }
        if (!$schema->hasTable(self::CACHE)) {
            $schema->create(self::CACHE, function ($t) {
                $t->string('file', 191)->primary();
                $t->longText('content');
                $t->dateTime('generated_at');
            });
        }
        if (!$schema->hasTable(self::LOG)) {
            $schema->create(self::LOG, function ($t) {
                $t->increments('id');
                $t->dateTime('started_at');
                $t->unsignedInteger('duration_ms');
                $t->string('trigger', 16);
                $t->string('status', 16);
                $t->text('counts')->nullable();
                $t->text('error')->nullable();
            });
        }
    }

    public static function uninstall(): void
    {
        foreach ([self::SETTINGS, self::CUSTOM, self::EXCLUSIONS, self::CACHE, self::LOG] as $table) {
            Capsule::schema()->dropIfExists($table);
        }
    }

    /** @return array<string,string> */
    public static function settings(): array
    {
        return Capsule::table(self::SETTINGS)->pluck('value', 'key')->map(fn ($v) => (string) $v)->all();
    }

    /** @param array<string,string> $values */
    public static function saveSettings(array $values): void
    {
        foreach ($values as $key => $value) {
            Capsule::table(self::SETTINGS)->updateOrInsert(['key' => $key], ['value' => $value]);
        }
    }

    /** @return list<string> "type:id" */
    public static function excludedKeys(): array
    {
        return Capsule::table(self::EXCLUSIONS)->where('type', '!=', 'pattern')->get(['type', 'ref_id'])
            ->map(fn ($r) => $r->type . ':' . $r->ref_id)->all();
    }

    /** @return list<string> */
    public static function patterns(): array
    {
        return Capsule::table(self::EXCLUSIONS)->where('type', 'pattern')->pluck('pattern')->all();
    }

    /**
     * @param list<string> $keys  "type:id"
     * @param list<string> $types item types whose exclusions are replaced; others are left alone
     */
    public static function saveExcludedKeys(array $keys, array $types): void
    {
        if (!$types) {
            return;
        }
        Capsule::connection()->transaction(function () use ($keys, $types) {
            Capsule::table(self::EXCLUSIONS)->whereIn('type', $types)->delete();
            foreach ($keys as $key) {
                [$type, $id] = explode(':', $key, 2);
                Capsule::table(self::EXCLUSIONS)->insert(['type' => $type, 'ref_id' => $id]);
            }
        });
    }

    /**
     * @param list<array{loc:string,priority:?string,changefreq:?string}> $rows
     * @param list<string> $patterns
     */
    public static function saveCustom(array $rows, array $patterns): void
    {
        Capsule::connection()->transaction(function () use ($rows, $patterns) {
            Capsule::table(self::CUSTOM)->delete();
            foreach ($rows as $r) {
                Capsule::table(self::CUSTOM)->insert($r);
            }
            Capsule::table(self::EXCLUSIONS)->where('type', 'pattern')->delete();
            foreach ($patterns as $p) {
                Capsule::table(self::EXCLUSIONS)->insert(['type' => 'pattern', 'pattern' => $p]);
            }
        });
    }

    /** @return list<array{loc:string,priority:?string,changefreq:?string}> */
    public static function customRows(): array
    {
        return Capsule::table(self::CUSTOM)->orderBy('id')->get(['loc', 'priority', 'changefreq'])
            ->map(fn ($r) => (array) $r)->all();
    }

    /** @param array<string,string> $files */
    public static function replaceCache(array $files): void
    {
        $now = date('Y-m-d H:i:s');
        Capsule::connection()->transaction(function () use ($files, $now) {
            Capsule::table(self::CACHE)->delete();
            foreach ($files as $file => $content) {
                Capsule::table(self::CACHE)->insert(['file' => $file, 'content' => $content, 'generated_at' => $now]);
            }
        });
    }

    public static function cached(string $file): ?object
    {
        return Capsule::table(self::CACHE)->where('file', $file)->first(['content', 'generated_at']);
    }

    public static function log(string $trigger, string $status, int $durationMs, array $counts, ?string $error): void
    {
        Capsule::table(self::LOG)->insert([
            'started_at'  => date('Y-m-d H:i:s'),
            'duration_ms' => $durationMs,
            'trigger'     => $trigger,
            'status'      => $status,
            'counts'      => json_encode($counts),
            'error'       => $error,
        ]);
        $old = Capsule::table(self::LOG)->orderBy('id', 'desc')->skip(self::LOG_KEEP)->take(PHP_INT_MAX)->pluck('id')->all();
        if ($old) {
            Capsule::table(self::LOG)->whereIn('id', $old)->delete();
        }
    }

    public static function logs(int $limit): array
    {
        return Capsule::table(self::LOG)->orderBy('id', 'desc')->take($limit)->get()->all();
    }
}
