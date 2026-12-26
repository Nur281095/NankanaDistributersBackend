<?php

namespace App\Services;

use App\Models\CustomerAddress;
use App\Models\DeliveryCoverageRequest;
use App\Models\DeliveryZone;

class DeliveryCoverageService
{
    /** Approximate distance to the nearest active boundary, in metres. */
    public function distanceToNearestBoundary(float $latitude, float $longitude): ?int
    {
        $distance = INF;
        $zones = DeliveryZone::query()->where('status', 'active')->whereNotNull('reviewed_at')->whereNotNull('geometry')->get();
        foreach ($zones as $zone) {
            $geometry = $zone->geometry;
            if (($geometry['type'] ?? null) !== 'MultiPolygon' || ! is_array($geometry['coordinates'] ?? null)) {
                return null;
            }
            foreach ($geometry['coordinates'] as $polygon) {
                foreach ($polygon as $ring) {
                    if (! is_array($ring) || count($ring) < 4) {
                        return null;
                    }
                    [, $ringDistance] = $this->ring($latitude, $longitude, $ring);
                    $distance = min($distance, $ringDistance);
                }
            }
        }

        return is_finite($distance) ? (int) round($distance) : null;
    }

    public function check(float $latitude, float $longitude, ?float $accuracy): array
    {
        $zones = DeliveryZone::query()->where('status', 'active')->whereNotNull('reviewed_at')->whereNotNull('geometry')->orderBy('priority')->orderBy('id')->get();
        if ($zones->isEmpty()) {
            return $this->result('coverage_unavailable', null, false, 'no_active_zones');
        }
        $near = false;
        $matched = null;
        foreach ($zones as $zone) {
            $geometry = $zone->geometry;
            if (($geometry['type'] ?? null) !== 'MultiPolygon' || ! is_array($geometry['coordinates'] ?? null)) {
                return $this->result('coverage_unavailable', null, false, 'invalid_geometry');
            }
            foreach ($geometry['coordinates'] as $polygon) {
                if (! is_array($polygon) || count($polygon) === 0) {
                    return $this->result('coverage_unavailable', null, false, 'invalid_geometry');
                }
                $inside = false;
                foreach ($polygon as $index => $ring) {
                    if (! is_array($ring) || count($ring) < 4) {
                        return $this->result('coverage_unavailable', null, false, 'invalid_geometry');
                    }
                    [$inRing, $distance] = $this->ring($latitude, $longitude, $ring);
                    $near = $near || $distance <= max(50, $accuracy ?? 50);
                    if ($index === 0) {
                        $inside = $inRing;
                    } elseif ($inRing) {
                        $inside = false;
                    }
                }
                if ($inside && $matched === null) {
                    $matched = $zone;
                }
            }
        }
        if ($accuracy === null || $accuracy > 100 || $near) {
            return $this->result('review_required', false, true, 'gps_or_boundary_uncertain');
        }
        if ($matched) {
            return $this->result('within_coverage', true, false, 'matched_zone', $matched);
        }
        if (! app(SettingsService::class)->get('delivery_coverage_ready', false)) {
            return $this->result('coverage_unavailable', null, false, 'coverage_not_ready');
        }

        return $this->result('outside_coverage', false, true, 'outside_zones');
    }

    public function forAddress(CustomerAddress $address): array
    {
        if ($address->latitude === null || $address->longitude === null) {
            return $this->result('location_missing', false, false, 'location_missing');
        }
        $result = $this->check((float) $address->latitude, (float) $address->longitude, $address->gps_accuracy_m === null ? null : (float) $address->gps_accuracy_m);
        if ($result['eligible'] === true) {
            return $result;
        }
        $request = $this->requestFor($address);
        if ($request && in_array($request->status, ['pending', 'approved', 'rejected'], true)) {
            return $this->result($request->status, $request->status === 'approved', false, 'request_'.$request->status);
        }
        // An enforced area blocks ordering here, so the buyer must be able to ask for a review.
        if (in_array($result['reason_code'], ['no_active_zones', 'coverage_not_ready'], true) && app(SettingsService::class)->isDeliveryAreaEnforced()) {
            $result['can_request_coverage'] = true;
        }

        return $result;
    }

    /**
     * Whether an order may be delivered to this address. The saved pin is judged as
     * exact (accuracy 0), so a poor GPS reading cannot skip the zone check.
     * Pins within 50 m of a boundary count as inside.
     *
     * @return array{status: string, can_request: bool, note: ?string}
     */
    public function orderCoverage(?CustomerAddress $address): array
    {
        if ($address === null || $address->latitude === null || $address->longitude === null) {
            return ['status' => 'location_missing', 'can_request' => false, 'note' => null];
        }
        $reason = $this->check((float) $address->latitude, (float) $address->longitude, 0.0)['reason_code'];
        if (in_array($reason, ['matched_zone', 'gps_or_boundary_uncertain'], true)) {
            return ['status' => 'inside', 'can_request' => false, 'note' => null];
        }
        $request = $this->requestFor($address);
        if ($request && in_array($request->status, ['pending', 'approved', 'rejected'], true)) {
            return ['status' => $request->status, 'can_request' => false, 'note' => $request->decision_note];
        }

        return ['status' => 'outside', 'can_request' => $request === null, 'note' => null];
    }

    private function requestFor(CustomerAddress $address): ?DeliveryCoverageRequest
    {
        return DeliveryCoverageRequest::query()->where('customer_address_id', $address->id)->where('location_revision', $address->location_revision)->first();
    }

    private function result(string $status, ?bool $eligible, bool $canRequest, string $reason, ?DeliveryZone $zone = null): array
    {
        return ['status' => $status, 'eligible' => $eligible, 'can_request_coverage' => $canRequest, 'reason_code' => $reason, 'zone' => $zone ? ['code' => $zone->code, 'name' => $zone->name, 'geometry_version' => $zone->geometry_version] : null];
    }

    private function ring(float $latitude, float $longitude, array $ring): array
    {
        $inside = false;
        $distance = INF;
        $scaleX = 111320 * cos(deg2rad($latitude));
        $scaleY = 111320;
        for ($i = 0, $j = count($ring) - 1; $i < count($ring); $j = $i++) {
            [$x1, $y1] = $ring[$j];
            [$x2, $y2] = $ring[$i];
            if (($y1 > $latitude) !== ($y2 > $latitude) && $longitude < ($x2 - $x1) * ($latitude - $y1) / ($y2 - $y1) + $x1) {
                $inside = ! $inside;
            }
            $ax = ($x1 - $longitude) * $scaleX;
            $ay = ($y1 - $latitude) * $scaleY;
            $dx = ($x2 - $x1) * $scaleX;
            $dy = ($y2 - $y1) * $scaleY;
            $length = $dx * $dx + $dy * $dy;
            $t = $length > 0 ? max(0, min(1, -($ax * $dx + $ay * $dy) / $length)) : 0;
            $distance = min($distance, hypot($ax + $t * $dx, $ay + $t * $dy));
        }

        return [$inside, $distance];
    }
}
