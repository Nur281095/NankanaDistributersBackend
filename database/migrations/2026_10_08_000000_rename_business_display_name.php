<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Customer-facing copies of the old business name, longest first
     * so a shorter spelling does not leave a trailing letter behind.
     *
     * @var array<string, string>
     */
    private array $replacements = [
        'Nankana Distributors' => 'Al Basit Traders',
        'Nankana Distributers' => 'Al Basit Traders',
        'Nankana Distributer' => 'Al Basit Traders',
    ];

    public function up(): void
    {
        $this->replaceIn('settings', ['value']);
        $this->replaceIn('home_sections', ['title', 'subtitle']);
        $this->replaceIn('home_slider_slides', ['title', 'subtitle']);
        $this->replaceIn('home_banners', ['title']);
        $this->replaceIn('email_templates', ['subject', 'body']);

        Cache::forget('app.public_settings');
    }

    public function down(): void
    {
        $reverse = array_flip($this->replacements);

        foreach ($reverse as $from => $to) {
            $this->replaceColumn('settings', 'value', $from, $to);
            $this->replaceColumn('home_sections', 'title', $from, $to);
            $this->replaceColumn('home_sections', 'subtitle', $from, $to);
            $this->replaceColumn('home_slider_slides', 'title', $from, $to);
            $this->replaceColumn('home_slider_slides', 'subtitle', $from, $to);
            $this->replaceColumn('home_banners', 'title', $from, $to);
            $this->replaceColumn('email_templates', 'subject', $from, $to);
            $this->replaceColumn('email_templates', 'body', $from, $to);
        }

        Cache::forget('app.public_settings');
    }

    /**
     * @param  list<string>  $columns
     */
    private function replaceIn(string $table, array $columns): void
    {
        if (! Schema::hasTable($table)) {
            return;
        }

        foreach ($columns as $column) {
            if (! Schema::hasColumn($table, $column)) {
                continue;
            }

            foreach ($this->replacements as $from => $to) {
                $this->replaceColumn($table, $column, $from, $to);
            }
        }
    }

    private function replaceColumn(string $table, string $column, string $from, string $to): void
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
            return;
        }

        DB::table($table)
            ->where($column, 'like', '%'.$from.'%')
            ->update([
                $column => DB::raw("REPLACE(`{$column}`, ".$this->quote($from).', '.$this->quote($to).')'),
            ]);
    }

    private function quote(string $value): string
    {
        return DB::getPdo()->quote($value);
    }
};
