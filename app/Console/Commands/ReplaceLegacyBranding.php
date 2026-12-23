<?php

namespace App\Console\Commands;

use App\CentralLogics\Helpers;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The database was first filled from the 6amMart demo data, so the old name and
 * links to its demo site can still sit in saved email templates and landing
 * page text. Code changes cannot reach those rows.
 *
 * Lists what it would change. Writes only with --apply. Safe to repeat.
 */
class ReplaceLegacyBranding extends Command
{
    protected $signature = 'urban-goodz:replace-legacy-branding {--apply : Save the changes. Without this, only list them}';

    protected $description = 'Replace 6amMart wording and demo links in saved emails and page text with Urban Goodz';

    private const TEMPLATE_COLUMNS = ['title', 'body', 'body_2', 'button_name', 'button_url', 'footer_text', 'copyright_text'];

    private const TABLES = [
        'email_templates' => self::TEMPLATE_COLUMNS,
        'rental_email_templates' => self::TEMPLATE_COLUMNS,
        'data_settings' => ['value'],
        'translations' => ['value'],
        'business_settings' => ['value'],
    ];

    /** business_settings also holds credentials, so only these keys are ever written. */
    private const BUSINESS_TEXT_KEYS = ['business_name', 'footer_text', 'cookies_text', 'landing_page_text', 'meta_title', 'meta_description'];

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $changed = 0;
        $leftover = [];

        DB::transaction(function () use ($apply, &$changed, &$leftover) {
            foreach (self::TABLES as $table => $columns) {
                if (! Schema::hasTable($table)) {
                    continue;
                }

                foreach (array_filter($columns, fn ($column) => Schema::hasColumn($table, $column)) as $column) {
                    $rows = DB::table($table)
                        ->where(fn ($query) => $query->where($column, 'like', '%6am%')->orWhere($column, 'like', '%sixam%'))
                        ->orderBy('id')
                        ->get();

                    foreach ($rows as $row) {
                        $where = "{$table} #{$row->id} {$column}".(isset($row->key) ? " ({$row->key})" : '');
                        $writable = $table !== 'business_settings' || in_array($row->key, self::BUSINESS_TEXT_KEYS, true);
                        $new = $writable ? self::rebrand($row->{$column}) : $row->{$column};

                        if ($new !== $row->{$column}) {
                            $changed++;
                            $this->line(($apply ? 'Changed ' : 'Would change ').$where);
                            if ($apply) {
                                DB::table($table)->where('id', $row->id)->update([$column => $new]);
                            }
                        }

                        if (preg_match('/6 ?am ?mart|6amtech|sixam/i', $new)) {
                            $leftover[] = $where;
                        }
                    }
                }
            }
        });

        if ($apply && $changed > 0) {
            Helpers::deleteCacheData('business_settings_all_data');
        }

        // Only the location is printed: a setting can hold a credential.
        foreach ($leftover as $where) {
            $this->warn("Left alone, check by hand: {$where}");
        }

        $this->info($apply ? "{$changed} saved texts changed." : "{$changed} saved texts would change. Run again with --apply to save.");

        return self::SUCCESS;
    }

    public static function rebrand(string $text): string
    {
        $site = rtrim((string) config('app.url'), '/');

        // Links first. Some values are JSON, where every slash is written "\/".
        $text = preg_replace_callback(
            '~https?:(\\\\?/)\1(?:6ammart|urban-goodz)-(?:admin|web|react)\.6amtech\.com((?:\\\\?/)store(?:\\\\?/)apply)?~i',
            function ($match) use ($site) {
                $slash = $match[1];
                $path = empty($match[2]) ? '' : '/vendor/apply';

                return str_replace('/', $slash, $site.$path);
            },
            $text
        );

        // Not inside an app id, email address or web address.
        return preg_replace('~(?<![\w.\-/@])(?:6 ?am ?mart|sixam ?mart)(?![\w\-]|\.\w)~i', 'Urban Goodz', $text);
    }
}
