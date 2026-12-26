<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\DeliveryZone;
use App\Support\Delivery\GeometryValidator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Loads a GeoJSON MultiPolygon as a draft. An admin reviews and activates it on the map. */
class ImportDeliveryZone extends Command
{
    protected $signature = 'delivery:import-zone
        {file : GeoJSON file holding a MultiPolygon geometry}
        {--code= : Zone code; the zone is created if missing}
        {--name= : Zone name, needed only when the zone is created}';

    protected $description = 'Import a delivery zone boundary as a draft (never changes live coverage)';

    public function handle(GeometryValidator $validator): int
    {
        $file = (string) $this->argument('file');
        $code = trim((string) $this->option('code'));
        $name = trim((string) $this->option('name'));

        if ($code === '') {
            $this->error('Pass --code.');

            return self::INVALID;
        }

        if (! is_file($file) || ! is_readable($file)) {
            $this->error("Cannot read file: {$file}");

            return self::FAILURE;
        }

        $geometry = json_decode((string) file_get_contents($file), true);

        if (! is_array($geometry)) {
            $this->error('The file is not valid JSON.');

            return self::FAILURE;
        }

        try {
            $validator->validate($geometry);
        } catch (ValidationException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $zone = DeliveryZone::query()->where('code', $code)->first();

        if ($zone === null && $name === '') {
            $this->error('This zone does not exist yet. Pass --name to create it.');

            return self::INVALID;
        }

        if ($zone?->draft_geometry !== null && ! $this->confirm("Zone {$code} already has a draft. Replace it?")) {
            $this->warn('Existing draft kept.');

            return self::FAILURE;
        }

        DB::transaction(function () use ($code, $name, $geometry): void {
            DeliveryZone::query()->firstOrCreate(['code' => $code], ['name' => $name]);
            $zone = DeliveryZone::query()->where('code', $code)->lockForUpdate()->firstOrFail();
            $zone->draft_geometry = $geometry;
            // An editor that already has this zone open gets a version conflict on save.
            $zone->draft_version++;
            $zone->save();
        });

        $this->info("Draft saved for {$code}. Review and activate it in the admin panel.");

        return self::SUCCESS;
    }
}
