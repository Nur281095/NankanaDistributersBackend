<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\DeliveryZone;
use App\Support\Delivery\CandidateDeliveryZoneGeometry;
use App\Support\Delivery\GeometryValidator;
use ArrayObject;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Support\Facades\DB;
use LogicException;
use RuntimeException;
use Throwable;

/**
 * Loads sourced candidate polygons into delivery_zones.draft_geometry for map review.
 *
 * Guarantees
 *  - Writes draft_geometry and draft_version only. The live geometry, status,
 *    geometry_version and both reviewer columns are read back after the write and
 *    the transaction is rolled back if any of them changed.
 *  - Never creates a zone, never replaces a draft that is already there.
 *  - Imports nothing unless --allow-unconfirmed is passed, because the business
 *    has not confirmed a settlement list for any route.
 *  - Safe to run repeatedly: a draft that is already this dataset is reported as
 *    unchanged and its version is left alone.
 *
 * Run it by hand. Do not add it to deploy scripts, composer scripts, the
 * scheduler or a service provider.
 *
 * THREE SEAMS TO CHECK AGAINST YOUR CODEBASE (written without sight of it)
 *  1. validationError(): assumes GeometryValidator::validate(array $geometry),
 *     which throws, returns false, or returns a list of messages when invalid.
 *     If that method is missing the command stops before writing anything.
 *  2. draft_version is treated as an integer that goes up by one per draft write.
 *  3. draft_geometry is written through the Eloquent model, as an array when the
 *     model casts the attribute and as a JSON string when it does not.
 *
 * Why not DeliveryZoneService: a console command has no authenticated Admin and
 * must not impersonate one. This command therefore claims no reviewer identity
 * and touches no reviewer field. It takes a row lock, refuses to write over any
 * existing draft and bumps draft_version, so an editor who had the zone open sees
 * a version conflict on save instead of silently losing or overwriting work. If
 * the service offers a draft-only method that accepts a system actor, call it in
 * writeDraft() and keep the checks around it.
 */
final class ImportCandidateDeliveryZones extends Command
{
    use ConfirmableTrait;

    /** Columns this command must leave exactly as it found them. */
    private const array PROTECTED_COLUMNS = [
        'geometry',
        'status',
        'geometry_version',
        'reviewed_by_admin_id',
        'reviewed_at',
    ];

    private const string PROVENANCE_TABLE = 'delivery_zone_candidate_imports';

    protected $signature = 'delivery-zones:import-candidates
        {--dry-run : Report what would happen without writing anything}
        {--allow-unconfirmed : Load candidates whose settlement list or endpoint the business has not confirmed}
        {--zone=* : Limit the run to one or more zone codes}
        {--force : Skip the confirmation prompt shown in production}';

    protected $description = 'Import sourced candidate delivery-zone polygons as drafts for review (never touches live geometry)';

    public function handle(GeometryValidator $validator): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $allowUnconfirmed = (bool) $this->option('allow-unconfirmed');
        $only = array_values(array_filter((array) $this->option('zone')));

        $unknown = array_diff($only, CandidateDeliveryZoneGeometry::codes());

        if ($unknown !== []) {
            $this->error('Unknown zone code(s): '.implode(', ', $unknown));

            return self::INVALID;
        }

        if (! $dryRun && ! $this->confirmToProceed()) {
            return self::FAILURE;
        }

        $results = [];

        foreach (CandidateDeliveryZoneGeometry::all() as $code => $candidate) {
            if ($only !== [] && ! in_array($code, $only, true)) {
                continue;
            }

            $results[] = $this->process($code, $candidate, $validator, $dryRun, $allowUnconfirmed);
        }

        $this->table(['Zone', 'Result', 'Detail'], array_map(
            static fn (array $row): array => [$row['code'], $row['result'], $row['detail']],
            $results,
        ));

        $counts = array_count_values(array_column($results, 'result'));
        ksort($counts);

        $this->line(($dryRun ? 'Dry run, nothing written. ' : '').'Totals: '.implode(', ', array_map(
            static fn (string $result, int $count): string => "{$result} {$count}",
            array_keys($counts),
            $counts,
        )));
        $this->line('Dataset '.CandidateDeliveryZoneGeometry::DATASET_VERSION.'. '.CandidateDeliveryZoneGeometry::OSM_ATTRIBUTION);

        return isset($counts['invalid']) || isset($counts['failed']) ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $candidate
     * @return array{code: string, result: string, detail: string}
     */
    private function process(string $code, array $candidate, GeometryValidator $validator, bool $dryRun, bool $allowUnconfirmed): array
    {
        $geometry = $candidate['geometry'];

        if ($geometry === null) {
            return $this->result($code, 'skipped', $candidate['review_state'].': '.$candidate['limitations'][0]);
        }

        $unconfirmed = array_values(array_intersect($candidate['flags'], [
            CandidateDeliveryZoneGeometry::FLAG_SETTLEMENTS_UNCONFIRMED,
            CandidateDeliveryZoneGeometry::FLAG_ENDPOINT_UNCONFIRMED,
        ]));

        if ($unconfirmed !== [] && ! $allowUnconfirmed) {
            return $this->result($code, 'skipped', implode(', ', $unconfirmed).': pass --allow-unconfirmed to load it as a draft for map review');
        }

        $error = $this->validationError($validator, $geometry);

        if ($error !== null) {
            return $this->result($code, 'invalid', 'GeometryValidator: '.$error);
        }

        try {
            return DB::transaction(fn (): array => $this->writeDraft($code, $candidate, $geometry, $dryRun));
        } catch (Throwable $e) {
            return $this->result($code, 'failed', 'rolled back: '.$e->getMessage());
        }
    }

    /**
     * @param  array<string, mixed>  $candidate
     * @param  array<string, mixed>  $geometry
     * @return array{code: string, result: string, detail: string}
     */
    private function writeDraft(string $code, array $candidate, array $geometry, bool $dryRun): array
    {
        /** @var DeliveryZone|null $zone */
        $zone = DeliveryZone::query()->where('code', $code)->lockForUpdate()->first();

        if ($zone === null) {
            return $this->result($code, 'skipped', 'no delivery_zones row with this code; this command never creates zones');
        }

        $existing = $this->toArray($zone->getAttribute('draft_geometry'));
        $currentVersion = (int) $zone->getAttribute('draft_version');

        if ($existing !== null) {
            if (CandidateDeliveryZoneGeometry::fingerprintOf($existing) === CandidateDeliveryZoneGeometry::fingerprintOf($geometry)) {
                return $this->result($code, 'unchanged', "draft already holds this dataset (draft_version {$currentVersion})");
            }

            return $this->result($code, 'skipped', "existing draft preserved (draft_version {$currentVersion}); clear it in the admin editor first if you want the candidate");
        }

        $positions = CandidateDeliveryZoneGeometry::positionCount($geometry);
        $polygons = count($geometry['coordinates']);
        $summary = "{$polygons} polygon(s), {$positions} positions, {$candidate['review_state']}";

        if ($dryRun) {
            return $this->result($code, 'would_import', $summary);
        }

        $before = $this->protectedSnapshot($zone);

        $zone->setAttribute(
            'draft_geometry',
            $zone->hasCast('draft_geometry') ? $geometry : json_encode($geometry, JSON_THROW_ON_ERROR),
        );
        $zone->setAttribute('draft_version', $currentVersion + 1);
        $zone->save();

        if ($this->protectedSnapshot($zone) !== $before) {
            throw new RuntimeException('a protected column changed while saving the draft (model event or observer?)');
        }

        $this->recordProvenance($zone, $code, $candidate, $geometry);

        return $this->result($code, 'imported', $summary.', draft_version '.($currentVersion + 1));
    }

    /**
     * Returns null when the geometry is valid, otherwise the reason.
     *
     * @param  array<string, mixed>  $geometry
     */
    private function validationError(GeometryValidator $validator, array $geometry): ?string
    {
        if (! method_exists($validator, 'validate')) {
            throw new LogicException(
                'GeometryValidator::validate() was not found. Point '.self::class.'::validationError() at your validator method. Nothing was written.'
            );
        }

        try {
            $outcome = $validator->validate($geometry);
        } catch (Throwable $e) {
            return $e->getMessage();
        }

        if ($outcome === false) {
            return 'rejected';
        }

        // A non-empty list is read as a list of error messages. A normalised
        // geometry would be an associative array with a "type" key.
        if (is_array($outcome) && $outcome !== [] && array_is_list($outcome)) {
            return implode('; ', array_map(
                static fn (mixed $message): string => is_scalar($message) ? (string) $message : (string) json_encode($message),
                $outcome,
            ));
        }

        return null;
    }

    /**
     * Raw database values of the columns this command must not change.
     */
    private function protectedSnapshot(DeliveryZone $zone): string
    {
        $row = $zone->getConnection()
            ->table($zone->getTable())
            ->where($zone->getKeyName(), $zone->getKey())
            ->first(self::PROTECTED_COLUMNS);

        return json_encode((array) $row, JSON_THROW_ON_ERROR);
    }

    /**
     * Keeps source metadata next to the import when the optional provenance
     * table exists. Without that table the metadata stays in the PHP class.
     *
     * @param  array<string, mixed>  $candidate
     * @param  array<string, mixed>  $geometry
     */
    private function recordProvenance(DeliveryZone $zone, string $code, array $candidate, array $geometry): void
    {
        $connection = $zone->getConnection();

        if (! $connection->getSchemaBuilder()->hasTable(self::PROVENANCE_TABLE)) {
            return;
        }

        $connection->table(self::PROVENANCE_TABLE)->insert([
            'delivery_zone_id' => $zone->getKey(),
            'zone_code' => $code,
            'dataset_version' => CandidateDeliveryZoneGeometry::DATASET_VERSION,
            'geometry_sha256' => CandidateDeliveryZoneGeometry::fingerprintOf($geometry),
            'review_state' => $candidate['review_state'],
            'sources' => json_encode($candidate['sources'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'limitations' => json_encode($candidate['limitations'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'attribution' => CandidateDeliveryZoneGeometry::OSM_ATTRIBUTION,
            'imported_at' => now(),
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function toArray(mixed $value): ?array
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_string($value)) {
            $decoded = json_decode($value, true);

            return is_array($decoded) ? $decoded : ['unreadable' => true];
        }

        if ($value instanceof ArrayObject) {
            return $value->getArrayCopy();
        }

        if ($value instanceof Arrayable) {
            return $value->toArray();
        }

        return is_array($value) ? $value : ['unreadable' => true];
    }

    /**
     * @return array{code: string, result: string, detail: string}
     */
    private function result(string $code, string $result, string $detail): array
    {
        return ['code' => $code, 'result' => $result, 'detail' => $detail];
    }
}
