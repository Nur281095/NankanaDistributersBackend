<?php

declare(strict_types=1);

use App\Models\DeliveryZone;
use App\Support\Delivery\CandidateDeliveryZoneGeometry as Candidates;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

const CDZ_COMMAND = 'delivery-zones:import-candidates';

const CDZ_PROTECTED = ['geometry', 'status', 'geometry_version', 'reviewed_by_admin_id', 'reviewed_at'];

/*
| Makes sure a row exists for each of the seven codes. If your migrations or
| seeders already create them, the existing rows are used untouched. The insert
| below is a guess at the minimum columns, and 'draft' / 'active' are guesses at
| your status values: swap in your DeliveryZone factory and real statuses.
*/
function cdzSeedZones(): void
{
    foreach (Candidates::codes() as $priority => $code) {
        if (DB::table('delivery_zones')->where('code', $code)->exists()) {
            continue;
        }

        DB::table('delivery_zones')->insert([
            'code' => $code,
            'name' => $code,
            'status' => 'draft',
            'priority' => $priority,
            'geometry_version' => 0,
            'draft_version' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}

/** Raw database row, so model casts cannot hide a change. */
function cdzRow(string $code): array
{
    return (array) DB::table('delivery_zones')->where('code', $code)->first();
}

function cdzAllRows(): array
{
    return array_map(static fn (string $code): array => cdzRow($code), Candidates::codes());
}

function cdzDraft(string $code): ?array
{
    $raw = cdzRow($code)['draft_geometry'] ?? null;

    return $raw === null ? null : json_decode((string) $raw, true);
}

/** A hand-drawn shape standing in for an administrator's own work. Not geography. */
function cdzHumanGeometry(): string
{
    return json_encode([
        'type' => 'MultiPolygon',
        'coordinates' => [[[[73.70, 31.45], [73.71, 31.45], [73.71, 31.46], [73.70, 31.46], [73.70, 31.45]]]],
    ]);
}

beforeEach(function (): void {
    cdzSeedZones();
});

it('imports nothing by default because no settlement list has been confirmed', function (): void {
    $before = cdzAllRows();

    $this->artisan(CDZ_COMMAND)->assertSuccessful();

    expect(cdzAllRows())->toBe($before);
});

it('writes nothing on a dry run', function (): void {
    $before = cdzAllRows();

    $this->artisan(CDZ_COMMAND, ['--dry-run' => true, '--allow-unconfirmed' => true])
        ->expectsOutputToContain('would_import')
        ->assertSuccessful();

    expect(cdzAllRows())->toBe($before);
});

it('stores candidates in draft_geometry only and leaves every live field alone', function (): void {
    $before = cdzAllRows();

    $this->artisan(CDZ_COMMAND, ['--allow-unconfirmed' => true])->assertSuccessful();

    foreach (Candidates::all() as $index => $zone) {
        $code = $zone['code'];
        $was = collect($before)->firstWhere('code', $code);
        $now = cdzRow($code);

        foreach (CDZ_PROTECTED as $column) {
            expect($now[$column])->toBe($was[$column], "{$code}.{$column}");
        }

        if ($zone['geometry'] === null) {
            expect($now['draft_geometry'])->toBeNull($code)
                ->and($now['draft_version'])->toBe($was['draft_version']);

            continue;
        }

        expect(Candidates::fingerprintOf(cdzDraft($code)))->toBe(Candidates::fingerprint($code))
            ->and((int) $now['draft_version'])->toBe((int) $was['draft_version'] + 1);
    }
});

it('never turns a zone active or reviewed, however incomplete the candidate', function (): void {
    $before = collect(cdzAllRows())->keyBy('code');

    $this->artisan(CDZ_COMMAND, ['--allow-unconfirmed' => true])->assertSuccessful();

    foreach (Candidates::codes() as $code) {
        $row = cdzRow($code);

        expect($row['status'])->toBe($before[$code]['status'], $code)
            ->and($row['reviewed_at'])->toBe($before[$code]['reviewed_at'])
            ->and($row['reviewed_by_admin_id'])->toBe($before[$code]['reviewed_by_admin_id'])
            ->and($row['geometry'])->toBe($before[$code]['geometry']);

        if ($before[$code]['status'] !== 'active') {
            expect($row['status'])->not->toBe('active');
        }
    }
});

it('passes every candidate through the application GeometryValidator', function (): void {
    // Same validator seam as a real import. A rejected geometry is listed as
    // "invalid" and makes the command fail.
    $this->artisan(CDZ_COMMAND, ['--dry-run' => true, '--allow-unconfirmed' => true])
        ->doesntExpectOutputToContain('invalid')
        ->assertSuccessful();
});

it('is safe to run again', function (): void {
    $this->artisan(CDZ_COMMAND, ['--allow-unconfirmed' => true])->assertSuccessful();
    $afterFirst = cdzAllRows();

    $this->artisan(CDZ_COMMAND, ['--allow-unconfirmed' => true])
        ->expectsOutputToContain('unchanged')
        ->assertSuccessful();

    expect(cdzAllRows())->toBe($afterFirst);
});

it('preserves a draft that a person has already made', function (): void {
    DB::table('delivery_zones')->where('code', 'buchaki')->update([
        'draft_geometry' => cdzHumanGeometry(),
        'draft_version' => 5,
    ]);
    $before = cdzRow('buchaki');

    $this->artisan(CDZ_COMMAND, ['--allow-unconfirmed' => true])
        ->expectsOutputToContain('existing draft preserved')
        ->assertSuccessful();

    expect(cdzRow('buchaki'))->toBe($before);
});

it('does not overwrite the live geometry of an active, reviewed zone', function (): void {
    DB::table('delivery_zones')->where('code', 'mandi-buchyana')->update([
        'status' => 'active',
        'geometry' => cdzHumanGeometry(),
        'geometry_version' => 3,
        'reviewed_at' => now()->subDay(),
    ]);
    $before = cdzRow('mandi-buchyana');

    $this->artisan(CDZ_COMMAND, ['--allow-unconfirmed' => true])->assertSuccessful();

    $after = cdzRow('mandi-buchyana');

    foreach (CDZ_PROTECTED as $column) {
        expect($after[$column])->toBe($before[$column], $column);
    }

    // The candidate sits beside the live geometry as a draft, for review only.
    expect(Candidates::fingerprintOf(cdzDraft('mandi-buchyana')))->toBe(Candidates::fingerprint('mandi-buchyana'));
});

it('never creates a zone that is missing from the table', function (): void {
    DB::table('delivery_zones')->where('code', 'buchaki')->delete();

    $this->artisan(CDZ_COMMAND, ['--allow-unconfirmed' => true])
        ->expectsOutputToContain('never creates zones')
        ->assertSuccessful();

    expect(DeliveryZone::query()->where('code', 'buchaki')->exists())->toBeFalse();
});

it('rejects an unknown zone code', function (): void {
    $this->artisan(CDZ_COMMAND, ['--zone' => ['lahore'], '--allow-unconfirmed' => true])->assertFailed();
});

it('has no code path that switches on coverage readiness or checkout enforcement', function (): void {
    $source = file_get_contents(app_path('Console/Commands/ImportCandidateDeliveryZones.php'));

    expect($source)->not->toContain('delivery_coverage_ready')
        ->not->toContain('checkout')
        ->not->toContain("'active'")
        ->not->toContain('reviewed_at\' =>')
        ->not->toContain('reviewed_by_admin_id\' =>');
});

it('is not on the schedule', function (): void {
    expect(app(Schedule::class)->events())->toBeArray();
    foreach (app(Schedule::class)->events() as $event) {
        expect((string) $event->command)->not->toContain(CDZ_COMMAND);
    }
});

it('leaves coverage settings unchanged', function (): void {
    DB::table('settings')->insert([
        ['key' => 'delivery_coverage_ready', 'value' => '0', 'type' => 'boolean', 'created_at' => now(), 'updated_at' => now()],
        ['key' => 'delivery_coverage_mode', 'value' => 'disabled', 'type' => 'string', 'created_at' => now(), 'updated_at' => now()],
    ]);
    $before = DB::table('settings')->whereIn('key', ['delivery_coverage_ready', 'delivery_coverage_mode'])->orderBy('key')->get()->toArray();
    $this->artisan(CDZ_COMMAND, ['--allow-unconfirmed' => true])->assertSuccessful();
    $after = DB::table('settings')->whereIn('key', ['delivery_coverage_ready', 'delivery_coverage_mode'])->orderBy('key')->get()->toArray();
    expect($after)->toEqual($before);
});
