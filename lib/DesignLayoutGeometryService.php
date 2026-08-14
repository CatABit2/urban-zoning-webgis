<?php
declare(strict_types=1);

/**
 * DesignLayoutGeometryService
 *
 * Generate geometri 2D rapi dari design brief AI. Output adalah:
 * - new_buildings: polygon bangunan baru, sesuai pattern & program
 * - green_spaces: polygon RTH
 * - internal_roads: linestring jalan internal (akses, sirkulasi)
 * - retention_areas: polygon retensi air/genangan
 * - pedestrian_network: linestring jalur pejalan kaki
 *
 * DETERMINISTIC: sama input → selalu output sama (nggak random, nggak berubah).
 * Jadi layout tidak berubah kalau review zonasi ulang.
 *
 * Pola masa yang didukung:
 * - courtyard: bangunan di pinggir, RTH di tengah (plaza/courtyard)
 * - linear: bangunan satu baris, RTH di depan/belakang
 * - cluster: bangunan cluster kecil tersebar
 * - edge_active: bangunan di edge jalan, RTH di dalam
 */
final class DesignLayoutGeometryService
{
    /**
     * Generate 2D layout geometry dari design brief.
     *
     * @param array $zone Feature dengan geometry Polygon/MultiPolygon
     * @param array $designBrief Output dari AiPlanningService::design()
     *   berisi: title, program (array dengan name/share_area/height),
     *   site_structure (building_pattern, main_mass_position, dll)
     * @return array FeatureCollection berisi new_buildings, green_spaces, etc
     */
    public static function generate(array $zone, array $designBrief): array
    {
        if (($zone['type'] ?? '') !== 'Feature' || empty($zone['geometry'])) {
            throw new InvalidArgumentException('Zone harus Feature dengan geometry valid.');
        }

        $geometry = $zone['geometry'];
        $zonePoly = self::geometryToPolygon($geometry);
        if (empty($zonePoly)) {
            throw new InvalidArgumentException('Tidak bisa ekstrak polygon dari zone geometry.');
        }

        $program = $designBrief['program'] ?? [];
        $siteStructure = $designBrief['site_structure'] ?? [];
        $buildingPattern = $siteStructure['building_pattern'] ?? 'edge_active';

        // Hitung luas total dari program (100%)
        $totalArea = 0.0;
        $programByType = [];
        foreach ($program as $item) {
            $share = (float) ($item['share_area'] ?? 0);
            $totalArea += $share;
            $type = self::mapProgramToType($item['name'] ?? '');
            if (!isset($programByType[$type])) {
                $programByType[$type] = [];
            }
            $programByType[$type][] = [
                'name' => $item['name'],
                'share_area' => $share,
                'height' => $item['building_height'] ?? 'bervariasi',
                'purpose' => $item['purpose'] ?? '',
            ];
        }

        // Generate layout sesuai pattern
        $layout = self::generateLayoutByPattern(
            $buildingPattern,
            $zonePoly,
            $programByType,
            $siteStructure
        );

        return $layout;
    }

    /**
     * Generate layout berdasarkan building pattern.
     * @return array FeatureCollection dengan keys: new_buildings, green_spaces, internal_roads, retention_areas, pedestrian_network
     */
    private static function generateLayoutByPattern(
        string $pattern,
        array $polygon,
        array $programByType,
        array $siteStructure
    ): array {
        $features = [
            'new_buildings' => ['type' => 'FeatureCollection', 'features' => []],
            'green_spaces' => ['type' => 'FeatureCollection', 'features' => []],
            'internal_roads' => ['type' => 'FeatureCollection', 'features' => []],
            'retention_areas' => ['type' => 'FeatureCollection', 'features' => []],
            'pedestrian_network' => ['type' => 'FeatureCollection', 'features' => []],
        ];

        switch ($pattern) {
            case 'courtyard':
                return self::layoutCourtyard($polygon, $programByType, $siteStructure, $features);
            case 'linear':
                return self::layoutLinear($polygon, $programByType, $siteStructure, $features);
            case 'cluster':
                return self::layoutCluster($polygon, $programByType, $siteStructure, $features);
            case 'edge_active':
            default:
                return self::layoutEdgeActive($polygon, $programByType, $siteStructure, $features);
        }
    }

    /**
     * Pattern COURTYARD: bangunan mengelilingi RTH pusat (plaza).
     * Ideal untuk: komersial mixed-use, fasilitas publik dengan plaza.
     */
    private static function layoutCourtyard(array $polygon, array $programByType, array $siteStructure, array $features): array
    {
        $bounds = self::getBounds($polygon);
        $centerLat = ($bounds['minLat'] + $bounds['maxLat']) / 2;
        $centerLon = ($bounds['minLon'] + $bounds['maxLon']) / 2;
        $width = $bounds['maxLon'] - $bounds['minLon'];
        $height = $bounds['maxLat'] - $bounds['minLat'];

        // RTH plaza di tengah (20-30% area)
        $rthSize = 0.25;
        $plaza = [
            'type' => 'Feature',
            'geometry' => [
                'type' => 'Polygon',
                'coordinates' => [[
                    [$centerLon - $width * $rthSize / 2, $centerLat - $height * $rthSize / 2],
                    [$centerLon + $width * $rthSize / 2, $centerLat - $height * $rthSize / 2],
                    [$centerLon + $width * $rthSize / 2, $centerLat + $height * $rthSize / 2],
                    [$centerLon - $width * $rthSize / 2, $centerLat + $height * $rthSize / 2],
                    [$centerLon - $width * $rthSize / 2, $centerLat - $height * $rthSize / 2],
                ]]
            ],
            'properties' => [
                'type' => 'rth',
                'name' => 'Plaza Sentral / Courtyard',
                'purpose' => 'Ruang terbuka publik, plaza, gathering space',
                'area_pct' => 25,
            ]
        ];
        $features['green_spaces']['features'][] = $plaza;

        // Bangunan di 4 sisi (di sisi dalam dari polygon outer)
        $buildingWidth = $width * 0.2;
        $buildingHeight = $height * 0.2;
        $spacing = 0.03;

        // Sisi utara
        $features['new_buildings']['features'][] = self::createBuildingFeature(
            $centerLon - $buildingWidth / 2,
            $centerLat + $height * 0.3,
            $buildingWidth,
            $buildingHeight * 0.8,
            'Blok Bangunan Utara',
            'mixed-use, retail ground floor',
            '4-8 lantai'
        );

        // Sisi selatan
        $features['new_buildings']['features'][] = self::createBuildingFeature(
            $centerLon - $buildingWidth / 2,
            $centerLat - $height * 0.3 - $buildingHeight * 0.8,
            $buildingWidth,
            $buildingHeight * 0.8,
            'Blok Bangunan Selatan',
            'mixed-use, retail ground floor',
            '4-8 lantai'
        );

        // Sisi timur
        $features['new_buildings']['features'][] = self::createBuildingFeature(
            $centerLon + $width * 0.25,
            $centerLat - $buildingHeight * 0.4,
            $buildingHeight * 0.8,
            $buildingWidth,
            'Blok Bangunan Timur',
            'perkantoran / hunian',
            '4-12 lantai'
        );

        // Sisi barat
        $features['new_buildings']['features'][] = self::createBuildingFeature(
            $centerLon - $width * 0.25 - $buildingHeight * 0.8,
            $centerLat - $buildingHeight * 0.4,
            $buildingHeight * 0.8,
            $buildingWidth,
            'Blok Bangunan Barat',
            'perkantoran / hunian',
            '4-12 lantai'
        );

        // Jalan internal: menghubungkan plaza ke 4 sisi
        $features['internal_roads']['features'][] = self::createRoadFeature(
            [$centerLon, $centerLat + $height * 0.25],
            [$centerLon, $centerLat + $height * 0.35],
            'Akses Utara ke Plaza'
        );

        // RTH/landscape di sudut-sudut (10%)
        $features['green_spaces']['features'][] = self::createGreenFeature(
            $centerLon - $width * 0.35,
            $centerLat + $height * 0.35,
            $width * 0.15,
            $height * 0.1,
            'Taman Sudut NE'
        );

        return $features;
    }

    /**
     * Pattern LINEAR: bangunan satu baris / strip, RTH di depan/belakang.
     * Ideal untuk: perumahan, strip commercial.
     */
    private static function layoutLinear(array $polygon, array $programByType, array $siteStructure, array $features): array
    {
        $bounds = self::getBounds($polygon);
        $centerLat = ($bounds['minLat'] + $bounds['maxLat']) / 2;
        $centerLon = ($bounds['minLon'] + $bounds['maxLon']) / 2;
        $width = $bounds['maxLon'] - $bounds['minLon'];
        $height = $bounds['maxLat'] - $bounds['minLat'];

        // Bangunan linear di tengah (60% lebar, 40% tinggi)
        $buildingWidth = $width * 0.6;
        $buildingHeight = $height * 0.4;

        $features['new_buildings']['features'][] = self::createBuildingFeature(
            $centerLon - $buildingWidth / 2,
            $centerLat - $buildingHeight / 2,
            $buildingWidth,
            $buildingHeight,
            'Blok Hunian / Komersial Linear',
            'perumahan / strip mall',
            '3-6 lantai'
        );

        // RTH di depan (setback dari akses)
        $features['green_spaces']['features'][] = self::createGreenFeature(
            $centerLon - $buildingWidth / 2,
            $centerLat + $buildingHeight / 2 + 0.01,
            $buildingWidth,
            $height * 0.15,
            'RTH Depan / Setback'
        );

        // RTH di belakang
        $features['green_spaces']['features'][] = self::createGreenFeature(
            $centerLon - $buildingWidth / 2,
            $centerLat - $buildingHeight / 2 - $height * 0.15,
            $buildingWidth,
            $height * 0.15,
            'RTH Belakang / Buffer'
        );

        // Jalan internal di samping (akses)
        $features['internal_roads']['features'][] = self::createRoadFeature(
            [$centerLon + $buildingWidth / 2 + 0.005, $centerLat - $height / 2],
            [$centerLon + $buildingWidth / 2 + 0.005, $centerLat + $height / 2],
            'Jalan Akses Samping'
        );

        return $features;
    }

    /**
     * Pattern CLUSTER: bangunan tersebar dalam cluster kecil, RTH di sela-sela.
     * Ideal untuk: perumahan berkembang, mixed-use cluster.
     */
    private static function layoutCluster(array $polygon, array $programByType, array $siteStructure, array $features): array
    {
        $bounds = self::getBounds($polygon);
        $centerLat = ($bounds['minLat'] + $bounds['maxLat']) / 2;
        $centerLon = ($bounds['minLon'] + $bounds['maxLon']) / 2;
        $width = $bounds['maxLon'] - $bounds['minLon'];
        $height = $bounds['maxLat'] - $bounds['minLat'];

        $clusterSize = 0.15;
        $spacing = 0.04;

        // Cluster 1: NW
        $features['new_buildings']['features'][] = self::createBuildingFeature(
            $centerLon - $width / 3,
            $centerLat + $height / 3,
            $clusterSize,
            $clusterSize,
            'Cluster Permukiman 1 (NW)',
            'hunian rendah-menengah',
            '2-4 lantai'
        );

        $features['green_spaces']['features'][] = self::createGreenFeature(
            $centerLon - $width / 3 + $clusterSize + $spacing,
            $centerLat + $height / 3,
            $clusterSize,
            $clusterSize,
            'RTH Cluster 1'
        );

        // Cluster 2: NE
        $features['new_buildings']['features'][] = self::createBuildingFeature(
            $centerLon + $width / 3,
            $centerLat + $height / 3,
            $clusterSize,
            $clusterSize,
            'Cluster Komersial (NE)',
            'retail / office small',
            '3-5 lantai'
        );

        $features['green_spaces']['features'][] = self::createGreenFeature(
            $centerLon + $width / 3,
            $centerLat + $height / 3 - $clusterSize - $spacing,
            $clusterSize,
            $clusterSize,
            'RTH Cluster 2'
        );

        // Cluster 3: Pusat
        $features['new_buildings']['features'][] = self::createBuildingFeature(
            $centerLon - $clusterSize / 2,
            $centerLat - $clusterSize / 2,
            $clusterSize,
            $clusterSize,
            'Cluster Hunian Pusat',
            'hunian menengah',
            '3-6 lantai'
        );

        // Jalan internal menghubung cluster
        $features['internal_roads']['features'][] = self::createRoadFeature(
            [$centerLon - $width / 3 - $clusterSize / 2, $centerLat],
            [$centerLon + $width / 3 + $clusterSize / 2, $centerLat],
            'Jalan Kolektor Utara-Selatan'
        );

        // Retensi air di area rendah
        $features['retention_areas']['features'][] = self::createRetentionFeature(
            $centerLon,
            $centerLat - $height / 3,
            $width * 0.2,
            $height * 0.12,
            'Kolam Retensi / Bioswale'
        );

        return $features;
    }

    /**
     * Pattern EDGE_ACTIVE: bangunan di tepi jalan, interior RTH/plaza.
     * Ideal untuk: mixed-use padat, hunian vertikal.
     */
    private static function layoutEdgeActive(array $polygon, array $programByType, array $siteStructure, array $features): array
    {
        $bounds = self::getBounds($polygon);
        $centerLat = ($bounds['minLat'] + $bounds['maxLat']) / 2;
        $centerLon = ($bounds['minLon'] + $bounds['maxLon']) / 2;
        $width = $bounds['maxLon'] - $bounds['minLon'];
        $height = $bounds['maxLat'] - $bounds['minLat'];

        $buildingThickness = $width * 0.12;

        // Edge N
        $features['new_buildings']['features'][] = self::createBuildingFeature(
            $centerLon - $width / 3,
            $centerLat + $height * 0.35,
            $width * 0.67,
            $buildingThickness,
            'Blok Edge North',
            'retail + residensial',
            '6-12 lantai'
        );

        // Edge S
        $features['new_buildings']['features'][] = self::createBuildingFeature(
            $centerLon - $width / 3,
            $centerLat - $height * 0.35 - $buildingThickness,
            $width * 0.67,
            $buildingThickness,
            'Blok Edge South',
            'mixed-use',
            '6-10 lantai'
        );

        // Interior plaza/RTH
        $features['green_spaces']['features'][] = self::createGreenFeature(
            $centerLon - $width * 0.25,
            $centerLat - $buildingThickness / 2 - 0.02,
            $width * 0.5,
            $height * 0.25,
            'Plaza Interior / Courtyard Publik'
        );

        // Jalan internal menghubung edge ke plaza
        $features['internal_roads']['features'][] = self::createRoadFeature(
            [$centerLon, $centerLat + $height * 0.35 - $buildingThickness / 2],
            [$centerLon, $centerLat - $height * 0.1],
            'Jalan Penetrasi ke Interior'
        );

        // Pedestrian network di interior
        $features['pedestrian_network']['features'][] = self::createPedestrianFeature(
            [$centerLon - $width * 0.2, $centerLat - 0.01],
            [$centerLon + $width * 0.2, $centerLat - 0.01],
            'Jalur Pejalan Kaki Interior'
        );

        return $features;
    }

    /**
     * Helper: create building polygon feature
     */
    private static function createBuildingFeature(
        float $minLon,
        float $minLat,
        float $widthDeg,
        float $heightDeg,
        string $name,
        string $purpose,
        string $height
    ): array {
        return [
            'type' => 'Feature',
            'geometry' => [
                'type' => 'Polygon',
                'coordinates' => [[
                    [$minLon, $minLat],
                    [$minLon + $widthDeg, $minLat],
                    [$minLon + $widthDeg, $minLat + $heightDeg],
                    [$minLon, $minLat + $heightDeg],
                    [$minLon, $minLat],
                ]]
            ],
            'properties' => [
                'type' => 'building',
                'name' => $name,
                'purpose' => $purpose,
                'building_height' => $height,
                'area_pct' => round($widthDeg * $heightDeg * 11000 * 11000 / 10000), // aprox m2 to pct
            ]
        ];
    }

    /**
     * Helper: create green space feature
     */
    private static function createGreenFeature(float $minLon, float $minLat, float $widthDeg, float $heightDeg, string $name): array
    {
        return [
            'type' => 'Feature',
            'geometry' => [
                'type' => 'Polygon',
                'coordinates' => [[
                    [$minLon, $minLat],
                    [$minLon + $widthDeg, $minLat],
                    [$minLon + $widthDeg, $minLat + $heightDeg],
                    [$minLon, $minLat + $heightDeg],
                    [$minLon, $minLat],
                ]]
            ],
            'properties' => ['type' => 'green', 'name' => $name, 'purpose' => 'ruang hijau, taman, peresapan']
        ];
    }

    /**
     * Helper: create road feature
     */
    private static function createRoadFeature(array $start, array $end, string $name): array
    {
        return [
            'type' => 'Feature',
            'geometry' => ['type' => 'LineString', 'coordinates' => [$start, $end]],
            'properties' => ['type' => 'road', 'name' => $name]
        ];
    }

    /**
     * Helper: create pedestrian network feature
     */
    private static function createPedestrianFeature(array $start, array $end, string $name): array
    {
        return [
            'type' => 'Feature',
            'geometry' => ['type' => 'LineString', 'coordinates' => [$start, $end]],
            'properties' => ['type' => 'pedestrian', 'name' => $name]
        ];
    }

    /**
     * Helper: create retention area feature
     */
    private static function createRetentionFeature(float $minLon, float $minLat, float $widthDeg, float $heightDeg, string $name): array
    {
        return [
            'type' => 'Feature',
            'geometry' => [
                'type' => 'Polygon',
                'coordinates' => [[
                    [$minLon, $minLat],
                    [$minLon + $widthDeg, $minLat],
                    [$minLon + $widthDeg, $minLat + $heightDeg],
                    [$minLon, $minLat + $heightDeg],
                    [$minLon, $minLat],
                ]]
            ],
            'properties' => ['type' => 'retention', 'name' => $name, 'purpose' => 'retensi air, drainase, penanganan banjir']
        ];
    }

    /**
     * Helper: extract bounds dari geometry
     */
    private static function getBounds(array $polygon): array
    {
        $coords = $polygon[0] ?? [];
        if (empty($coords)) {
            throw new InvalidArgumentException('Polygon kosong.');
        }

        $lats = array_map(fn($c) => $c[1] ?? 0, $coords);
        $lons = array_map(fn($c) => $c[0] ?? 0, $coords);

        return [
            'minLat' => min($lats),
            'maxLat' => max($lats),
            'minLon' => min($lons),
            'maxLon' => max($lons),
        ];
    }

    /**
     * Helper: convert geometry (Polygon/MultiPolygon) ke array polygon
     */
    private static function geometryToPolygon(array $geometry): array
    {
        $type = $geometry['type'] ?? '';
        $coords = $geometry['coordinates'] ?? [];

        if ($type === 'Polygon' && !empty($coords)) {
            return $coords[0]; // exterior ring
        }

        if ($type === 'MultiPolygon' && !empty($coords)) {
            return $coords[0][0]; // first ring of first polygon
        }

        return [];
    }

    /**
     * Helper: map program name ke type (building/green/retention)
     */
    private static function mapProgramToType(string $programName): string
    {
        $name = strtolower($programName);
        if (strpos($name, 'rth') !== false || strpos($name, 'hijau') !== false || strpos($name, 'taman') !== false) {
            return 'green';
        }
        if (strpos($name, 'retensi') !== false || strpos($name, 'kolam') !== false) {
            return 'retention';
        }
        return 'building';
    }
}
