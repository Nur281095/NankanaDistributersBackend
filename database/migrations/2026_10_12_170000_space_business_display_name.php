<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->replace('AlBasit Traders', 'Al Basit Traders');
        Cache::forget('app.public_settings');
    }

    public function down(): void
    {
        $this->replace('Al Basit Traders', 'AlBasit Traders');
        Cache::forget('app.public_settings');
    }

    private function replace(string $from, string $to): void
    {
        $tables = [
            'settings' => ['value'],
            'home_sections' => ['title', 'subtitle'],
            'home_slider_slides' => ['title', 'subtitle'],
            'home_banners' => ['title'],
            'email_templates' => ['subject', 'body'],
        ];

        foreach ($tables as $table => $columns) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            foreach ($columns as $column) {
                if (! Schema::hasColumn($table, $column)) {
                    continue;
                }

                DB::table($table)
                    ->where($column, 'like', '%'.$from.'%')
                    ->update([
                        $column => DB::raw(
                            "REPLACE(`{$column}`, ".$this->quote($from).', '.$this->quote($to).')'
                        ),
                    ]);
            }
        }
    }

    private function quote(string $value): string
    {
        return DB::getPdo()->quote($value);
    }
};
