<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\Delivery\CandidateDeliveryZoneGeometry;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Re-downloads every OpenStreetMap way behind the candidate polygons and compares
 * it, coordinate by coordinate, with what CandidateDeliveryZoneGeometry holds.
 *
 * Read-only: it writes nothing to the database. It needs outbound HTTPS to
 * api.openstreetmap.org (free, no key). Run it by hand on a developer machine
 * before importing; it is not meant for deploys, schedules or CI without network.
 *
 * "match"            the class holds exactly the current OSM geometry
 * "changed upstream" OSM was edited after 2026-12-20; review the difference
 * "MISMATCH"         same OSM version but different coordinates: do not import
 */
final class VerifyCandidateDeliveryZoneSources extends Command
{
    private const float TOLERANCE_DEGREES = 1.0e-7;

    protected $signature = 'delivery-zones:verify-candidate-sources';

    protected $description = 'Compare candidate delivery-zone polygons with their OpenStreetMap source ways (read-only)';

    public function handle(): int
    {
        $rows = [];
        $problem = false;

        foreach (CandidateDeliveryZoneGeometry::candidatePolygons() as $ref => $polygon) {
            try {
                [$status, $detail] = $this->check($polygon);
            } catch (Throwable $e) {
                [$status, $detail] = ['unreachable', $e->getMessage()];
            }

            $problem = $problem || $status !== 'match';
            $rows[] = [$ref, $polygon['name'], $status, $detail];
        }

        $this->table(['OSM feature', 'Name', 'Result', 'Detail'], $rows);
        $this->line(CandidateDeliveryZoneGeometry::OSM_ATTRIBUTION);

        return $problem ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $polygon
     * @return array{0: string, 1: string}
     */
    private function check(array $polygon): array
    {
        $response = Http::withHeaders([
            'User-Agent' => config('app.name', 'Laravel').' delivery-zone source check',
        ])->acceptJson()->timeout(20)->get(
            "https://api.openstreetmap.org/api/0.6/way/{$polygon['osm_id']}/full.json"
        );

        if (! $response->successful()) {
            return ['unreachable', 'HTTP '.$response->status()];
        }

        $nodes = [];
        $way = null;

        foreach ($response->json('elements', []) as $element) {
            if (($element['type'] ?? null) === 'node') {
                $nodes[$element['id']] = [(float) $element['lon'], (float) $element['lat']];
            } elseif (($element['type'] ?? null) === 'way') {
                $way = $element;
            }
        }

        if ($way === null) {
            return ['unreachable', 'way missing from the response'];
        }

        $ring = [];

        foreach ($way['nodes'] as $nodeId) {
            if (! isset($nodes[$nodeId])) {
                return ['unreachable', "node {$nodeId} missing from the response"];
            }

            $ring[] = $nodes[$nodeId];
        }

        $version = (int) ($way['version'] ?? 0);
        $same = $this->sameRing($polygon['ring'], $ring);

        if ($same) {
            return ['match', count($ring)." positions, OSM version {$version}"];
        }

        if ($version !== $polygon['osm_version']) {
            return ['changed upstream', "OSM version {$version}, class holds version {$polygon['osm_version']}"];
        }

        return ['MISMATCH', "same OSM version {$version} but coordinates differ; fix the class before importing"];
    }

    /**
     * Closed rings are equal when they hold the same positions in the same
     * cyclic order, whichever position they start at and whichever way round.
     *
     * @param  list<array{0: float, 1: float}>  $a
     * @param  list<array{0: float, 1: float}>  $b
     */
    private function sameRing(array $a, array $b): bool
    {
        array_pop($a);
        array_pop($b);

        $count = count($a);

        if ($count === 0 || $count !== count($b)) {
            return false;
        }

        foreach ([$b, array_reverse($b)] as $candidate) {
            for ($shift = 0; $shift < $count; $shift++) {
                $equal = true;

                for ($i = 0; $i < $count; $i++) {
                    $p = $a[$i];
                    $q = $candidate[($i + $shift) % $count];

                    if (abs($p[0] - $q[0]) > self::TOLERANCE_DEGREES || abs($p[1] - $q[1]) > self::TOLERANCE_DEGREES) {
                        $equal = false;
                        break;
                    }
                }

                if ($equal) {
                    return true;
                }
            }
        }

        return false;
    }
}
