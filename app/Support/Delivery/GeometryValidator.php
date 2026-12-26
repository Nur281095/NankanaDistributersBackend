<?php

namespace App\Support\Delivery;

use Illuminate\Validation\ValidationException;

class GeometryValidator
{
    /** Validate GeoJSON longitude/latitude coordinates and polygon topology. */
    public function validate(array $geometry): void
    {
        if (($geometry['type'] ?? null) !== 'MultiPolygon' || ! isset($geometry['coordinates']) || ! is_array($geometry['coordinates']) || ! array_is_list($geometry['coordinates']) || count($geometry['coordinates']) < 1 || count($geometry['coordinates']) > 100) {
            $this->invalid('Provide a GeoJSON MultiPolygon containing 1 to 100 polygons.');
        }
        $count = 0;
        $polygons = [];
        foreach ($geometry['coordinates'] as $polygon) {
            if (! is_array($polygon) || ! array_is_list($polygon) || count($polygon) < 1 || count($polygon) > 100) {
                $this->invalid('Each polygon must contain between 1 and 100 rings.');
            }
            $rings = [];
            foreach ($polygon as $ring) {
                if (! is_array($ring) || ! array_is_list($ring) || count($ring) < 4 || ($count += count($ring)) > 1000) {
                    $this->invalid('Each ring must have at least four positions and the geometry must have at most 1000 positions.');
                }
                $points = [];
                foreach ($ring as $point) {
                    if (! is_array($point) || ! array_is_list($point) || count($point) !== 2 || (! is_int($point[0]) && ! is_float($point[0])) || (! is_int($point[1]) && ! is_float($point[1])) || ! is_finite((float) $point[0]) || ! is_finite((float) $point[1]) || abs($point[0]) > 180 || abs($point[1]) > 90) {
                        $this->invalid('Each position must contain valid numeric longitude and latitude.');
                    }
                    $points[] = [(float) $point[0], (float) $point[1]];
                }
                if ($points[0] !== $points[count($points) - 1]) {
                    $this->invalid('Each ring must be closed.');
                }
                $area = 0.0;
                $segments = count($points) - 1;
                for ($i = 0; $i < $segments; $i++) {
                    if ($points[$i] === $points[$i + 1] || abs($points[$i][0] - $points[$i + 1][0]) > 180) {
                        $this->invalid('A ring contains a duplicate or unsupported segment.');
                    }
                    $area += $points[$i][0] * $points[$i + 1][1] - $points[$i + 1][0] * $points[$i][1];
                    for ($j = 0; $j < $i; $j++) {
                        if ($j === $i - 1 || ($j === 0 && $i === $segments - 1)) {
                            continue;
                        }
                        if ($this->intersects($points[$i], $points[$i + 1], $points[$j], $points[$j + 1])) {
                            $this->invalid('A ring crosses or touches itself.');
                        }
                    }
                }
                if (abs($area) < 1e-12) {
                    $this->invalid('A ring must enclose a nonzero area.');
                }
                $rings[] = $points;
            }
            foreach ($rings as $i => $ring) {
                if ($i === 0) {
                    continue;
                }
                if (! $this->contains($rings[0], $ring[0]) || $this->ringsIntersect($rings[0], $ring)) {
                    $this->invalid('Each hole must lie strictly inside its exterior ring.');
                }
                for ($j = 1; $j < $i; $j++) {
                    if ($this->ringsIntersect($rings[$j], $ring) || $this->contains($rings[$j], $ring[0]) || $this->contains($ring, $rings[$j][0])) {
                        $this->invalid('Polygon holes must not overlap or touch.');
                    }
                }
            }
            foreach ($polygons as $other) {
                foreach ($other as $otherRing) {
                    foreach ($rings as $ring) {
                        if ($this->ringsIntersect($otherRing, $ring)) {
                            $this->invalid('MultiPolygon components must not cross or touch.');
                        }
                    }
                }
                if ($this->inPolygon($other, $rings[0][0]) || $this->inPolygon($rings, $other[0][0])) {
                    $this->invalid('MultiPolygon components must not overlap.');
                }
            }
            $polygons[] = $rings;
        }
    }

    private function inPolygon(array $polygon, array $point): bool
    {
        if (! $this->contains($polygon[0], $point)) {
            return false;
        }
        foreach (array_slice($polygon, 1) as $hole) {
            if ($this->contains($hole, $point)) {
                return false;
            }
        }

        return true;
    }

    private function contains(array $ring, array $point): bool
    {
        $inside = false;
        for ($i = 0, $j = count($ring) - 1; $i < count($ring); $j = $i++) {
            [$x1, $y1] = $ring[$j];
            [$x2, $y2] = $ring[$i];
            if (($y1 > $point[1]) !== ($y2 > $point[1]) && $point[0] < ($x2 - $x1) * ($point[1] - $y1) / ($y2 - $y1) + $x1) {
                $inside = ! $inside;
            }
        }

        return $inside;
    }

    private function ringsIntersect(array $a, array $b): bool
    {
        for ($i = 0; $i < count($a) - 1; $i++) {
            for ($j = 0; $j < count($b) - 1; $j++) {
                if ($this->intersects($a[$i], $a[$i + 1], $b[$j], $b[$j + 1])) {
                    return true;
                }
            }
        }

        return false;
    }

    private function intersects(array $a, array $b, array $c, array $d): bool
    {
        $cross = fn ($p, $q, $r) => ($q[0] - $p[0]) * ($r[1] - $p[1]) - ($q[1] - $p[1]) * ($r[0] - $p[0]);
        $on = fn ($p, $q, $r) => $r[0] >= min($p[0], $q[0]) && $r[0] <= max($p[0], $q[0]) && $r[1] >= min($p[1], $q[1]) && $r[1] <= max($p[1], $q[1]);
        $abC = $cross($a, $b, $c);
        $abD = $cross($a, $b, $d);
        $cdA = $cross($c, $d, $a);
        $cdB = $cross($c, $d, $b);
        if (($abC > 0 && $abD < 0 || $abC < 0 && $abD > 0) && ($cdA > 0 && $cdB < 0 || $cdA < 0 && $cdB > 0)) {
            return true;
        }

        return ($abC == 0 && $on($a, $b, $c)) || ($abD == 0 && $on($a, $b, $d)) || ($cdA == 0 && $on($c, $d, $a)) || ($cdB == 0 && $on($c, $d, $b));
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['geometry' => $message]);
    }
}
