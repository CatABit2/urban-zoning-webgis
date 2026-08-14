<?php
declare(strict_types=1);

final class SpatialScorer
{
    public static function bboxFromBoundary(array $geometry): array
    {
        $coordinates = [];
        self::collectCoordinates($geometry['coordinates'] ?? [], $coordinates);
        if (!$coordinates) throw new InvalidArgumentException('Koordinat polygon batas tidak valid.');
        $longitudes = array_column($coordinates, 0); $latitudes = array_column($coordinates, 1);
        return [min($latitudes) - 0.001, min($longitudes) - 0.001, max($latitudes) + 0.001, max($longitudes) + 0.001];
    }

    public static function createGrid(array $bbox, int $cellSizeMeters, array $boundary): array
    {
        [$south, $west, $north, $east] = $bbox;
        $latStep = $cellSizeMeters / 111320;
        $lonStep = $cellSizeMeters / (111320 * cos(deg2rad(($south + $north) / 2)));
        $cells = [];
        $row = 0;
        for ($lat = $south; $lat < $north; $lat += $latStep, $row++) {
            $col = 0;
            for ($lon = $west; $lon < $east; $lon += $lonStep, $col++) {
                $lat2 = min($lat + $latStep, $north); $lon2 = min($lon + $lonStep, $east);
                $centerLat = ($lat + $lat2) / 2; $centerLon = ($lon + $lon2) / 2;
                if (!self::insideBoundary($centerLon, $centerLat, $boundary['geometry'])) continue;
                $polygon = [[[$lon,$lat],[$lon2,$lat],[$lon2,$lat2],[$lon,$lat2],[$lon,$lat]]];
                $cells[] = ['row' => $row, 'col' => $col, 'lat' => $centerLat, 'lon' => $centerLon,
                    'geometry' => ['type'=>'Polygon','coordinates'=>$polygon]];
            }
        }
        return $cells;
    }

    public static function cellsFromPlanningUnits(array $units, array $boundary): array
    {
        $cells = [];
        foreach (($units['features'] ?? []) as $index => $feature) {
            $geometry = $feature['geometry'] ?? []; $type = $geometry['type'] ?? '';
            if (!in_array($type, ['Polygon','MultiPolygon'], true)) continue;
            $points = []; self::collectCoordinates($geometry['coordinates'] ?? [], $points);
            if (!$points) continue;
            $lon = array_sum(array_column($points, 0)) / count($points);
            $lat = array_sum(array_column($points, 1)) / count($points);
            if (!self::insideBoundary($lon, $lat, $boundary['geometry'])) continue;
            $cells[] = ['row'=>$index, 'col'=>0, 'lat'=>$lat, 'lon'=>$lon, 'geometry'=>$geometry];
        }
        return $cells;
    }

    private static function insideBoundary(float $lon, float $lat, array $geometry): bool
    {
        $polygons = $geometry['type'] === 'Polygon' ? [$geometry['coordinates']] : ($geometry['coordinates'] ?? []);
        foreach ($polygons as $polygon) {
            if (self::insideRing($lon, $lat, $polygon[0] ?? [])) {
                foreach (array_slice($polygon, 1) as $hole) if (self::insideRing($lon, $lat, $hole)) continue 2;
                return true;
            }
        }
        return false;
    }

    private static function insideRing(float $x, float $y, array $ring): bool
    {
        $inside = false; $count = count($ring);
        for ($i = 0, $j = $count - 1; $i < $count; $j = $i++) {
            [$xi, $yi] = $ring[$i]; [$xj, $yj] = $ring[$j];
            if ((($yi > $y) !== ($yj > $y)) && ($x < ($xj - $xi) * ($y - $yi) / (($yj - $yi) ?: 1e-12) + $xi)) $inside = !$inside;
        }
        return $inside;
    }

    private static function collectCoordinates(array $value, array &$coordinates): void
    {
        if (count($value) === 2 && is_numeric($value[0]) && is_numeric($value[1])) { $coordinates[] = $value; return; }
        foreach ($value as $child) if (is_array($child)) self::collectCoordinates($child, $coordinates);
    }

    public static function attachScores(array $cells, array $osm): array
    {
        $lookup = [];
        foreach ($cells as $index => $cell) $lookup[$cell['row'] . ':' . $cell['col']] = $index;
        foreach ($cells as &$cell) {
            $slope = self::slope($cell, $cells, $lookup);
            $road = self::nearest($cell, $osm['road']);
            $logistics = self::nearest($cell, $osm['logistics']);
            $facility = self::nearest($cell, $osm['facility']);
            // Fasilitas yang jatuh di dalam/amat dekat blok ini adalah aset
            // eksisting. Nilai ini dipakai untuk melindungi sekolah, pasar,
            // puskesmas, dan bangunan layanan dari rekomendasi yang keliru.
            $facilityExisting = self::nearbyDensity($cell, $osm['facility'], 180);
            $water = self::nearest($cell, $osm['water']);
            $bridge = self::nearest($cell, $osm['bridge']);
            $railway = self::nearest($cell, $osm['railway'] ?? []);
            $activityDensity = self::nearbyDensity($cell, $osm['activity'], 1200);
            $residentialDensity = self::nearbyDensity($cell, $osm['residential'] ?? [], 1200);
            $commercialDensity = self::nearbyDensity($cell, $osm['commercial'] ?? [], 1200);
            $industrialDensity = self::nearbyDensity($cell, $osm['industrial'] ?? [], 1200);
            $buildingDensity = self::nearbyDensity($cell, $osm['building'] ?? [], 800);
            $cell['scores'] = [
                'akses_jalan' => self::nearScore($road, 1500),
                'akses_logistik' => self::nearScore($logistics, 4000),
                'fasilitas_publik' => self::nearScore($facility, 2500),
                'kondisi_topografi' => max(0, 1 - min($slope / 8, 1)),
                'keamanan_lingkungan' => self::floodSafetyScore($water, (float)$cell['elevation']),
            ];
            $buildingDataAvailable = !empty($osm['building']);
            $railwayDataAvailable = !empty($osm['railway']);
            $cell['metrics'] = compact('road', 'logistics', 'facility', 'facilityExisting', 'water', 'bridge', 'railway', 'slope', 'activityDensity', 'residentialDensity', 'commercialDensity', 'industrialDensity', 'buildingDensity', 'buildingDataAvailable', 'railwayDataAvailable');
        }
        unset($cell);
        return $cells;
    }

    public static function recommend(array $scores, array $weights): array
    {
        $recommendations = [];
        foreach ($weights as $zone => $zoneWeights) {
            $value = 0.0;
            foreach ($zoneWeights as $criterion => $weight) $value += ($scores[$criterion] ?? 0) * $weight;
            $recommendations[$zone] = round($value, 5);
        }
        arsort($recommendations);
        $rawZone = array_key_first($recommendations); $score = $recommendations[$rawZone];
        $labels = ['Perumahan'=>'Hunian & Permukiman','Komersial'=>'Komersial & Mixed-use','Industri'=>'Industri & Logistik','Fasilitas Publik'=>'Fasilitas Publik','RTH'=>'RTH & Retensi Air'];
        $zone = $labels[$rawZone] ?? $rawZone;
        return ['zone' => $score >= 0.45 ? $zone : 'Tidak Direkomendasikan', 'score' => $score, 'all' => $recommendations];
    }

    public static function recommendProject(array $scores, array $metrics): array
    {
        $density = min((float)$metrics['activityDensity'] / 12, 1);
        $waterNeed = 1 - min((float)$metrics['water'] / 600, 1);
        $bridgeGap = min((float)$metrics['bridge'] / 3000, 1);
        $projects = [
            'Peningkatan Akses Jalan' => 0.50 * (1 - $scores['akses_jalan']) + 0.30 * $density + 0.20 * $scores['akses_logistik'],
            'Jembatan / Konektivitas Sungai' => 0.45 * $waterNeed + 0.35 * $bridgeGap + 0.20 * $density,
            'Drainase / Penanganan Genangan' => 0.65 * (1 - $scores['keamanan_lingkungan']) + 0.35 * $density,
        ];
        arsort($projects); $project = array_key_first($projects); $score = $projects[$project];
        $reason = match ($project) {
            'Peningkatan Akses Jalan' => 'Akses jalan utama masih rendah pada area dengan aktivitas terbangun.',
            'Jembatan / Konektivitas Sungai' => 'Dekat badan air dan jarak ke jembatan terdekat relatif jauh.',
            default => 'Kerawanan lingkungan dan intensitas bangunan menunjukkan kebutuhan pengelolaan genangan.',
        };
        return ['project' => $score >= 0.45 ? $project : 'Belum Ada Prioritas Proyek', 'score' => round($score, 5), 'reason' => $reason, 'all' => $projects];
    }

    private static function slope(array $cell, array $cells, array $lookup): float
    {
        $east = $lookup[$cell['row'] . ':' . ($cell['col'] + 1)] ?? null;
        $south = $lookup[($cell['row'] + 1) . ':' . $cell['col']] ?? null;
        $dx = $east === null ? 0 : $cells[$east]['elevation'] - $cell['elevation'];
        $dy = $south === null ? 0 : $cells[$south]['elevation'] - $cell['elevation'];
        return rad2deg(atan(sqrt($dx*$dx + $dy*$dy) / 800));
    }

    private static function nearest(array $cell, array $points): float
    {
        if (!$points) return 10000.0;
        $nearest = INF;
        foreach ($points as $point) $nearest = min($nearest, self::haversine($cell['lat'], $cell['lon'], $point['lat'], $point['lon']));
        return $nearest;
    }
    private static function nearbyDensity(array $cell, array $points, float $radius): int
    {
        $count = 0;
        foreach ($points as $point) if (self::haversine($cell['lat'], $cell['lon'], $point['lat'], $point['lon']) <= $radius) $count++;
        return $count;
    }
    private static function haversine(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $r = 6371000; $dLat = deg2rad($lat2-$lat1); $dLon = deg2rad($lon2-$lon1);
        $a = sin($dLat/2)**2 + cos(deg2rad($lat1))*cos(deg2rad($lat2))*sin($dLon/2)**2;
        return $r * 2 * atan2(sqrt($a), sqrt(1-$a));
    }
    private static function nearScore(float $distance, float $ideal): float { return max(0, 1 - min($distance / $ideal, 1)); }
    private static function floodSafetyScore(float $waterDistance, float $elevation): float
    {
        $distanceScore = min($waterDistance / 800, 1);
        $elevationScore = max(0, min(($elevation + 1) / 8, 1));
        return 0.7 * $distanceScore + 0.3 * $elevationScore;
    }
}
