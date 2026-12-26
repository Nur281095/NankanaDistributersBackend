<?php

declare(strict_types=1);

use App\Support\Delivery\CandidateDeliveryZoneGeometry as Candidates;

/*
|--------------------------------------------------------------------------
| Point-in-geometry helper used only by these tests
|--------------------------------------------------------------------------
| Edge rule defined here: a point exactly on an outer ring or on a hole ring
| counts as INSIDE (covered). Check that App\Services\DeliveryCoverageService
| uses the same rule; if it does not, change cdzCovers() to match and rerun.
*/

function cdzOnSegment(float $px, float $py, float $ax, float $ay, float $bx, float $by): bool
{
    $cross = ($bx - $ax) * ($py - $ay) - ($by - $ay) * ($px - $ax);

    if (abs($cross) > 1.0e-12) {
        return false;
    }

    return $px >= min($ax, $bx) - 1.0e-12 && $px <= max($ax, $bx) + 1.0e-12
        && $py >= min($ay, $by) - 1.0e-12 && $py <= max($ay, $by) + 1.0e-12;
}

/** true = strictly inside, false = outside, null = on the ring itself. */
function cdzRingContains(float $lon, float $lat, array $ring): ?bool
{
    $inside = false;
    $last = count($ring) - 1;

    for ($i = 0; $i < $last; $i++) {
        [$ax, $ay] = $ring[$i];
        [$bx, $by] = $ring[$i + 1];

        if (cdzOnSegment($lon, $lat, $ax, $ay, $bx, $by)) {
            return null;
        }

        if (($ay > $lat) !== ($by > $lat) && $lon < ($bx - $ax) * ($lat - $ay) / ($by - $ay) + $ax) {
            $inside = ! $inside;
        }
    }

    return $inside;
}

function cdzCovers(array $geometry, float $lon, float $lat): bool
{
    foreach ($geometry['coordinates'] as $polygon) {
        $outer = cdzRingContains($lon, $lat, $polygon[0]);

        if ($outer === null) {
            return true;
        }

        if ($outer === false) {
            continue;
        }

        $inHole = false;

        foreach (array_slice($polygon, 1) as $hole) {
            $state = cdzRingContains($lon, $lat, $hole);

            if ($state === null) {
                return true;
            }

            if ($state === true) {
                $inHole = true;
                break;
            }
        }

        if (! $inHole) {
            return true;
        }
    }

    return false;
}

const CDZ_ZONES_WITH_GEOMETRY = ['buchaki', 'mandi-buchyana'];

it('represents exactly the seven existing zone codes', function (): void {
    expect(array_keys(Candidates::all()))->toBe([
        'nankana-city',
        'shahkot-road',
        'manawala-road',
        'mangtawala-road',
        'buchaki',
        'warbuton',
        'mandi-buchyana',
    ])->and(Candidates::codes())->toBe(array_keys(Candidates::all()));
});

it('keeps every candidate in draft and never claims a review', function (): void {
    foreach (Candidates::all() as $code => $zone) {
        expect($zone['status'])->toBe('draft', $code)
            ->and($zone)->not->toHaveKey('reviewed_at')
            ->and($zone)->not->toHaveKey('reviewed_by_admin_id')
            ->and($zone['review_state'])->toBeIn([Candidates::REVIEW_BOUNDARY_MISSING, Candidates::REVIEW_PARTIAL]);
    }

    expect(json_encode(Candidates::all()))->not->toContain('"status":"active"');
});

it('marks missing geometry explicitly instead of inventing a polygon', function (): void {
    foreach (Candidates::all() as $code => $zone) {
        expect($zone['limitations'])->not->toBeEmpty($code);

        if ($zone['geometry'] === null) {
            expect($zone['review_state'])->toBe(Candidates::REVIEW_BOUNDARY_MISSING, $code)
                ->and($zone['flags'])->toContain(Candidates::FLAG_BOUNDARY_MISSING)
                ->and($zone['geometry_coverage'])->toBe('none');
        } else {
            expect($zone['review_state'])->toBe(Candidates::REVIEW_PARTIAL, $code)
                ->and($zone['flags'])->toContain(Candidates::FLAG_BOUNDARY_PARTIAL)
                ->and($zone['geometry_coverage'])->toBe('partial');
        }
    }

    expect(array_keys(Candidates::withGeometry()))->toBe(CDZ_ZONES_WITH_GEOMETRY);
});

it('does not present any settlement list or uncertain endpoint as confirmed', function (): void {
    foreach (Candidates::all() as $code => $zone) {
        expect($zone['flags'])->toContain(Candidates::FLAG_SETTLEMENTS_UNCONFIRMED);

        foreach ($zone['settlements'] as $settlement) {
            expect($settlement['confirmation'])->toBe('unconfirmed')
                ->and(array_key_exists($settlement['proximity'], Candidates::PROXIMITY_BANDS))->toBeTrue();
        }
    }

    foreach (['mangtawala-road', 'mandi-buchyana'] as $code) {
        expect(Candidates::get($code)['flags'])->toContain(Candidates::FLAG_ENDPOINT_UNCONFIRMED)
            ->and(Candidates::get($code)['endpoint']['state'])->toBe(Candidates::FLAG_ENDPOINT_UNCONFIRMED);
    }
});

it('ships valid GeoJSON MultiPolygons with closed rings in longitude, latitude order', function (string $code): void {
    $geometry = Candidates::geometryFor($code);

    expect($geometry)->toHaveKeys(['type', 'coordinates'])
        ->and($geometry['type'])->toBe('MultiPolygon')
        ->and(count($geometry['coordinates']))->toBeGreaterThanOrEqual(1)->toBeLessThanOrEqual(100);

    foreach ($geometry['coordinates'] as $polygon) {
        expect(count($polygon))->toBeGreaterThanOrEqual(1)->toBeLessThanOrEqual(100);

        foreach ($polygon as $ring) {
            expect(count($ring))->toBeGreaterThanOrEqual(4)
                ->and($ring[0])->toBe($ring[count($ring) - 1]);

            foreach ($ring as $position) {
                expect($position)->toHaveCount(2);

                [$lon, $lat] = $position;

                // The whole study area lies inside this window. A swapped
                // [lat, lon] pair (31.x, 73.x) fails both bounds.
                expect($lon)->toBeFloat()->toBeGreaterThan(73.4)->toBeLessThan(74.1)
                    ->and($lat)->toBeFloat()->toBeGreaterThan(31.2)->toBeLessThan(31.7);
            }
        }
    }

    expect(Candidates::positionCount($geometry))->toBeLessThanOrEqual(1000);
})->with(CDZ_ZONES_WITH_GEOMETRY);

it('keeps the source rings whole: no simplification, no dropped vertices', function (): void {
    // Vertex counts equal the node lists of the OSM ways on 2026-12-20.
    $expected = [
        'way/1081678997' => 22,
        'way/1082210794' => 8,
        'way/1081930671' => 12,
        'way/1081930676' => 7,
        'way/1327236723' => 32,
    ];

    foreach (Candidates::candidatePolygons() as $ref => $polygon) {
        expect(count($polygon['ring']))->toBe($expected[$ref], $ref)
            ->and($polygon['positions'])->toBe($expected[$ref]);
    }
});

it('cites an OpenStreetMap source and licence for every polygon in a draft', function (string $code): void {
    $zone = Candidates::get($code);
    $featureIds = array_column($zone['sources'], 'feature_id');

    foreach (Candidates::candidatePolygons() as $ref => $polygon) {
        if ($polygon['zone'] !== $code || ! $polygon['included_in_draft']) {
            continue;
        }

        expect($featureIds)->toContain($ref);
    }

    foreach ($zone['sources'] as $source) {
        expect($source)->toHaveKeys(['name', 'url', 'feature_id', 'retrieved_at', 'license']);

        if (str_starts_with((string) $source['feature_id'], 'way/')) {
            expect($source['url'])->toStartWith('https://www.openstreetmap.org/way/')
                ->and($source['license'])->toContain('ODbL')
                ->and($source['retrieved_at'])->toMatch('/^\d{4}-\d{2}-\d{2}$/');
        }
    }

    expect($zone['attribution'])->toContain('OpenStreetMap contributors');
})->with(CDZ_ZONES_WITH_GEOMETRY);

/*
| Inside points. None of these is independent ground truth: no source other
| than OpenStreetMap was found for these villages. The first two are separate
| OSM features (place nodes) from the polygons; the third is derived from the
| polygon itself and only proves the helper and the ring agree.
*/
it('covers a location inside a sourced village polygon', function (string $code, float $lon, float $lat): void {
    expect(cdzCovers(Candidates::geometryFor($code), $lon, $lat))->toBeTrue();
})->with([
    'OSM place node 9913877117 "Zafarwal" in way/1081678997 (separate OSM feature, same data source)' => ['mandi-buchyana', 73.6382391, 31.4317981],
    'OSM place node 9918092262 "Selwan" in way/1082210794 (separate OSM feature, same data source)' => ['mandi-buchyana', 73.5989027, 31.4270418],
    'Nominatim label point of way/1081930671 "Talwandian" (derived from the polygon, not independent)' => ['buchaki', 73.6805253, 31.3955099],
]);

/*
| Outside points, all OSM place nodes of other settlements. The endpoint towns
| are listed on purpose: they have no polygon, so the partial drafts do not
| cover them. These tests document that gap; they do not approve it.
*/
it('does not cover a location outside the sourced polygons', function (string $code, float $lon, float $lat): void {
    expect(cdzCovers(Candidates::geometryFor($code), $lon, $lat))->toBeFalse();
})->with([
    'OSM node 2667308200 "Nankana Sahib" vs mandi-buchyana draft' => ['mandi-buchyana', 73.7090967, 31.4548712],
    'OSM node 2667308200 "Nankana Sahib" vs buchaki draft' => ['buchaki', 73.7090967, 31.4548712],
    'OSM node 4418945889 "Mandi Buchyana" (endpoint, no polygon: known gap)' => ['mandi-buchyana', 73.557496, 31.4242434],
    'OSM node 4027045914 "Bucheki" (endpoint, no polygon: known gap)' => ['buchaki', 73.6616575, 31.3075359],
    'OSM node 9913877062 "Kot Dayal Das" (on the road, no polygon: known gap)' => ['mandi-buchyana', 73.657294, 31.4398643],
    'OSM node 9936377889 "Kot Rehmat" (on the road, no polygon: known gap)' => ['buchaki', 73.6666981, 31.3413389],
]);

it('treats a point exactly on the boundary as covered', function (): void {
    $geometry = Candidates::geometryFor('buchaki');
    [$lon, $lat] = $geometry['coordinates'][0][0][0];

    // A ring vertex of way/1081930671. See the edge rule at the top of this file.
    expect(cdzCovers($geometry, $lon, $lat))->toBeTrue();
});

it('handles holes and several polygons correctly', function (): void {
    // Synthetic shapes in a local test grid. They are not geography and must
    // never be imported; they only exercise the helper.
    $geometry = [
        'type' => 'MultiPolygon',
        'coordinates' => [
            [
                [[0.0, 0.0], [10.0, 0.0], [10.0, 10.0], [0.0, 10.0], [0.0, 0.0]],
                [[4.0, 4.0], [4.0, 6.0], [6.0, 6.0], [6.0, 4.0], [4.0, 4.0]],
            ],
            [
                [[20.0, 0.0], [30.0, 0.0], [30.0, 10.0], [20.0, 10.0], [20.0, 0.0]],
            ],
        ],
    ];

    expect(cdzCovers($geometry, 2.0, 2.0))->toBeTrue()      // first polygon, outside the hole
        ->and(cdzCovers($geometry, 5.0, 5.0))->toBeFalse()   // inside the hole
        ->and(cdzCovers($geometry, 4.0, 5.0))->toBeTrue()    // on the hole edge
        ->and(cdzCovers($geometry, 25.0, 5.0))->toBeTrue()   // second polygon
        ->and(cdzCovers($geometry, 15.0, 5.0))->toBeFalse()  // gap between polygons
        ->and(cdzCovers($geometry, 10.0, 5.0))->toBeTrue();  // on the outer edge
});

it('fingerprints a geometry the same way every time and differently per zone', function (): void {
    expect(Candidates::fingerprint('buchaki'))->toBe(Candidates::fingerprint('buchaki'))
        ->and(Candidates::fingerprint('buchaki'))->not->toBe(Candidates::fingerprint('mandi-buchyana'))
        ->and(Candidates::fingerprint('nankana-city'))->toBeNull();
});
