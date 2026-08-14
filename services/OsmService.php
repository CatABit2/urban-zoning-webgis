<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../lib/HttpClient.php';
require_once __DIR__ . '/../lib/FileCache.php';
require_once __DIR__ . '/ExistingBuildingService.php';

final class OsmService
{
    public function collect(array $bbox, bool $useLocalData = true): array
    {
        if ($useLocalData) {
            $local = $this->collectLocal($bbox);
            if ($local) return $local;
        }
        // Versi cache dinaikkan ketika jaringan jalan lokal ditambahkan agar
        // hasil lama yang hanya berisi jalan utama tidak dipakai kembali.
        $cacheKey = 'osm-v10-offline-labels-' . implode('-', $bbox);
        $cached = FileCache::get($cacheKey, OSM_CACHE_SECONDS);
        if ($cached) return $cached;
        [$south, $west, $north, $east] = $bbox;
        $box = "$south,$west,$north,$east";
        $query = "[out:json][timeout:120];(\n"
            . "way[highway~\"^(primary|trunk|secondary|tertiary)$\"]($box);\n"
            . "way[bridge=yes]($box);\n"
            . "nwr[landuse~\"^(residential|commercial|industrial)$\"]($box);\n"
            . "nwr[amenity~\"^(school|kindergarten|college|university|hospital|clinic|marketplace|bus_station|ferry_terminal|townhall|fire_station|police)$\"]($box);\n"
            . "nwr[shop]($box);\n"
            . "nwr[landuse=industrial]($box);\n"
            . "nwr[man_made~\"^(works|warehouse)$\"]($box);\n"
            . "nwr[railway=station]($box);\n"
            . "nwr[harbour=yes]($box);\n"
            . "way[waterway~\"^(river|stream|canal)$\"]($box);\n"
            . "nwr[railway~\"^(rail|light_rail|subway|tram|station|halt)$\"]($box);\n"
            . "nwr[natural=water]($box);\n"
            . ");out center tags;";
        $data = null; $lastError = null;
        foreach (OVERPASS_URLS as $endpoint) {
            try { $data = HttpClient::postFormJson($endpoint, ['data' => $query]); break; }
            catch (Throwable $error) { $lastError = $error; }
        }
        if (!$data) {
            $stale = FileCache::get($cacheKey, 1, true);
            if ($stale) return $stale;
            throw new RuntimeException('Server OpenStreetMap sedang membatasi permintaan. Tunggu 2-5 menit lalu coba lagi. ' . ($lastError?->getMessage() ?? ''));
        }
        $groups = ['road' => [], 'bridge' => [], 'building' => [], 'building_features' => [], 'residential_buildings'=>[], 'commercial_buildings'=>[], 'industrial_buildings'=>[], 'public_buildings'=>[], 'activity' => [], 'residential' => [], 'commercial' => [], 'industrial' => [], 'logistics' => [], 'facility' => [], 'water' => [], 'water_features' => [], 'railway' => [], 'rail_lines' => [], 'labels'=>[]];
        foreach (($data['elements'] ?? []) as $element) {
            $tags = $element['tags'] ?? [];
            $point = $this->point($element);
            if (!$point) continue;
            if (isset($tags['highway'])) $groups['road'][] = $point;
            if (($tags['bridge'] ?? '') === 'yes') $groups['bridge'][] = $point;
            $landuse = $tags['landuse'] ?? '';
            if (in_array($landuse, ['residential', 'commercial', 'industrial'], true)) {
                $groups['activity'][] = $point;
                $groups[$landuse][] = $point;
            }
            if (isset($tags['waterway']) || ($tags['natural'] ?? '') === 'water') $groups['water'][] = $point;
            if (isset($tags['railway'])) $groups['railway'][] = $point;
            if (isset($tags['shop']) || isset($tags['amenity'])) $groups['facility'][] = $point;
            if (!empty($tags['name'])) $groups['labels'][] = $this->label($point, (string)$tags['name'], isset($tags['highway']) ? 'road' : (isset($tags['place']) ? 'place' : 'facility'));
            if (($tags['landuse'] ?? '') === 'industrial' || isset($tags['harbour']) || isset($tags['railway']) || in_array(($tags['amenity'] ?? ''), ['bus_station', 'ferry_terminal'], true) || in_array(($tags['man_made'] ?? ''), ['works', 'warehouse'], true)) $groups['logistics'][] = $point;
        }
        // Jalan lokal diperlukan untuk membentuk blok kota. Hanya geometri
        // jalan yang diminta, sehingga tetap jauh lebih ringan daripada
        // mengunduh footprint seluruh bangunan.
        $roadQuery = "[out:json][timeout:150];(way[highway~\"^(primary|trunk|secondary|tertiary|residential|unclassified|living_street)$\"]($box);way[railway~\"^(rail|light_rail|subway|tram)$\"]($box););out geom tags;";
        $roadData = null;
        foreach (OVERPASS_URLS as $endpoint) {
            try { $roadData = HttpClient::postFormJson($endpoint, ['data' => $roadQuery]); break; }
            catch (Throwable $error) { $lastError = $error; }
        }
        $groups['road_lines'] = [];
        foreach (($roadData['elements'] ?? []) as $road) {
            $coordinates = array_map(fn($point) => [(float)$point['lon'], (float)$point['lat']], $road['geometry'] ?? []);
            if (count($coordinates) < 2) continue;
            if (isset($road['tags']['railway'])) {
                $groups['rail_lines'][] = ['type'=>'Feature','geometry'=>['type'=>'LineString','coordinates'=>$coordinates],'properties'=>['railway'=>$road['tags']['railway'],'name'=>$road['tags']['name'] ?? 'Jalur kereta api']];
            } else {
                $groups['road_lines'][] = ['type'=>'Feature','geometry'=>['type'=>'LineString','coordinates'=>$coordinates],'properties'=>['highway'=>$road['tags']['highway'] ?? 'road','name'=>$road['tags']['name'] ?? 'Jalan']];
                if (!empty($road['tags']['name'])) $groups['labels'][]=$this->label(['lat'=>$coordinates[intdiv(count($coordinates),2)][1],'lon'=>$coordinates[intdiv(count($coordinates),2)][0]], (string)$road['tags']['name'], 'road');
            }
        }
        $waterQuery = "[out:json][timeout:120];(way[natural=water]($box);way[waterway~\"^(river|stream|canal|drain)$\"]($box););out geom tags;";
        $waterData = null;
        foreach (OVERPASS_URLS as $endpoint) {
            try { $waterData = HttpClient::postFormJson($endpoint, ['data' => $waterQuery]); break; }
            catch (Throwable $error) { $lastError = $error; }
        }
        foreach (($waterData['elements'] ?? []) as $water) {
            $coordinates = array_map(fn($point) => [(float)$point['lon'], (float)$point['lat']], $water['geometry'] ?? []);
            if (count($coordinates) < 2) continue;
            $closed = count($coordinates) >= 4 && $coordinates[0] === $coordinates[count($coordinates) - 1];
            $groups['water_features'][] = ['type'=>'Feature','geometry'=>$closed ? ['type'=>'Polygon','coordinates'=>[$coordinates]] : ['type'=>'LineString','coordinates'=>$coordinates],'properties'=>['waterway'=>$water['tags']['waterway'] ?? 'water','name'=>$water['tags']['name'] ?? 'Sungai / badan air']];
        }
        if (BUILDING_ANALYSIS_ENABLED) {
            $buildingQuery = "[out:json][timeout:180];way[building]($box);out geom tags;";
            $buildingData = null;
            foreach (OVERPASS_URLS as $endpoint) {
                try { $buildingData = HttpClient::postFormJson($endpoint, ['data'=>$buildingQuery]); break; }
                catch (Throwable $error) { $lastError = $error; }
            }
            foreach (($buildingData['elements'] ?? []) as $building) {
                $coordinates = array_map(fn($point) => [(float)$point['lon'], (float)$point['lat']], $building['geometry'] ?? []);
                if (count($coordinates) < 4 || $coordinates[0] !== $coordinates[count($coordinates)-1]) continue;
                $feature = ['type'=>'Feature','geometry'=>['type'=>'Polygon','coordinates'=>[$coordinates]],'properties'=>array_merge($building['tags'] ?? [], ['osm_id'=>(string)($building['id']??'')])];
                $groups['building_features'][] = $feature; $point=$this->geoJsonPoint($feature['geometry']); if($point)$groups['building'][]=$point;
                if ($point && !empty($feature['properties']['name'])) $groups['labels'][]=$this->label($point,(string)$feature['properties']['name'],'building');
                $use = ExistingBuildingService::use($feature['properties']);
                $key = $use === 'public' ? 'public_buildings' : $use . '_buildings'; if (isset($groups[$key])) $groups[$key][]=$feature;
            }
        }
        FileCache::put($cacheKey, $groups);
        return $groups;
    }

    private function point(array $element): ?array
    {
        if (isset($element['lat'], $element['lon'])) return ['lat' => (float)$element['lat'], 'lon' => (float)$element['lon']];
        if (isset($element['center']['lat'], $element['center']['lon'])) return ['lat' => (float)$element['center']['lat'], 'lon' => (float)$element['center']['lon']];
        if (!empty($element['geometry'])) {
            $middle = $element['geometry'][intdiv(count($element['geometry']), 2)];
            return ['lat' => (float)$middle['lat'], 'lon' => (float)$middle['lon']];
        }
        return null;
    }

    private function collectLocal(array $bbox): ?array
    {
        $roadsFile = LOCAL_OSM_DATA_DIR . '/roads.geojson';
        if (!is_file($roadsFile)) return null;
        $groups = ['road'=>[], 'bridge'=>[], 'building'=>[], 'building_features'=>[], 'residential_buildings'=>[], 'commercial_buildings'=>[], 'industrial_buildings'=>[], 'public_buildings'=>[], 'activity'=>[], 'residential'=>[], 'commercial'=>[], 'industrial'=>[], 'logistics'=>[], 'facility'=>[], 'water'=>[], 'water_features'=>[], 'road_lines'=>[], 'railway'=>[], 'rail_lines'=>[], 'labels'=>[]];
        /*
         * buildings.geojson dari satu provinsi dapat berisi ratusan ribu poligon.
         * Jangan json_decode file itu pada setiap request PHP: PMTiles sudah
         * menampilkannya sebagai footprint bangunan di peta offline. Apabila nanti
         * dibutuhkan untuk skor kepadatan, sediakan building_density.geojson yang
         * kecil (titik/centroid), bukan footprint mentah buildings.geojson.
         */
        $files = ['roads'=>'road_lines', 'road_labels'=>'facility', 'poi_labels'=>'facility', 'railways'=>'railway', 'stations'=>'railway', 'building_density'=>'building', 'bridges'=>'bridge', 'activity'=>'activity', 'facilities'=>'facility', 'facilities_area'=>'facility', 'places'=>'facility', 'logistics'=>'logistics', 'water'=>'water', 'waterways'=>'water'];
        foreach ($files as $file => $group) {
            $path = LOCAL_OSM_DATA_DIR . '/' . $file . '.geojson';
            if (!is_file($path)) continue;
            $data = json_decode((string)file_get_contents($path), true);
            foreach (($data['features'] ?? []) as $feature) {
                // File offline mencakup Banjarmasin dan sekitarnya. Jangan
                // mengirim fitur yang sama sekali tidak bersinggungan dengan
                // area studi saat ini.
                if (!$this->geometryIntersectsBbox($feature['geometry'] ?? [], $bbox)) continue;
                if ($file === 'roads') {
                    $highway = (string)($feature['properties']['highway'] ?? '');
                    if (!in_array($highway, ['motorway', 'trunk', 'primary', 'secondary', 'tertiary', 'residential', 'unclassified', 'living_street'], true)) continue;
                    $groups['road_lines'][] = $feature;
                    $point = $this->geoJsonPoint($feature['geometry'] ?? []);
                    if ($point) $groups['road'][] = $point;
                    if ($point && ($name = $this->featureName($feature['properties'] ?? []))) $groups['labels'][]=$this->label($point,$name,'road');
                } elseif ($file === 'road_labels' || $file === 'poi_labels') {
                    $point = $this->geoJsonPoint($feature['geometry'] ?? []);
                    $name = $this->featureName($feature['properties'] ?? []);
                    if ($point && $name) $groups['labels'][] = $this->label($point, $name, $file === 'road_labels' ? 'road' : 'facility');
                } elseif ($file === 'railways') {
                    $groups['rail_lines'][] = $feature;
                    $point = $this->geoJsonPoint($feature['geometry'] ?? []);
                    if ($point) $groups['railway'][] = $point;
                } else {
                    $point = $this->geoJsonPoint($feature['geometry'] ?? []);
                    if ($point) $groups[$group][] = $point;
                    if ($point && ($name = $this->featureName($feature['properties'] ?? [])) && in_array($file,['facilities','facilities_area','places','stations'],true)) $groups['labels'][]=$this->label($point,$name,$file==='places'?'place':'facility');
                    if ($file === 'activity' && $point) {
                        $landuse = (string)($feature['properties']['landuse'] ?? '');
                        if (in_array($landuse, ['residential', 'commercial', 'industrial'], true)) $groups[$landuse][] = $point;
                    }
                    if (in_array($file, ['water', 'waterways'], true) && in_array(($feature['geometry']['type'] ?? ''), ['Polygon', 'MultiPolygon', 'LineString', 'MultiLineString'], true)) $groups['water_features'][] = $feature;
                }
            }
        }
        $buildingPath = LOCAL_OSM_DATA_DIR . '/buildings.geojson';
        if (BUILDING_ANALYSIS_ENABLED && is_file($buildingPath) && filesize($buildingPath) <= LOCAL_BUILDING_MAX_BYTES) {
            $buildingData = json_decode((string)file_get_contents($buildingPath), true);
            foreach (($buildingData['features'] ?? []) as $feature) {
                if (!$this->geometryIntersectsBbox($feature['geometry'] ?? [], $bbox)) continue;
                $groups['building_features'][]=$feature; $point=$this->geoJsonPoint($feature['geometry']??[]); if($point)$groups['building'][]=$point;
                if ($point && !empty($feature['properties']['name'])) $groups['labels'][]=$this->label($point,(string)$feature['properties']['name'],'building');
                $use=ExistingBuildingService::use($feature['properties']??[]); $key=$use==='public'?'public_buildings':$use.'_buildings'; if(isset($groups[$key]))$groups[$key][]=$feature;
            }
        }
        if (!$groups['road_lines']) throw new RuntimeException('File data offline roads.geojson kosong atau tidak valid.');
        return $groups;
    }

    private function geoJsonPoint(array $geometry): ?array
    {
        $points = []; $this->coordinates($geometry['coordinates'] ?? [], $points);
        if (!$points) return null;
        $middle = $points[intdiv(count($points), 2)];
        return ['lat'=>(float)$middle[1], 'lon'=>(float)$middle[0]];
    }
    private function label(array $point, string $name, string $kind): array
    {
        return ['type'=>'Feature','geometry'=>['type'=>'Point','coordinates'=>[(float)$point['lon'],(float)$point['lat']]],'properties'=>['name'=>$name,'kind'=>$kind]];
    }

    private function featureName(array $properties): string
    {
        $name = trim((string)($properties['name'] ?? ''));
        if ($name !== '') return $name;
        $tags = (string)($properties['other_tags'] ?? $properties['all_tags'] ?? '');
        if (preg_match('/"name"\s*=>\s*"([^"]+)"/', $tags, $matches)) return trim($matches[1]);
        return '';
    }

    private function coordinates(array $value, array &$points): void
    {
        if (count($value) === 2 && is_numeric($value[0]) && is_numeric($value[1])) { $points[] = $value; return; }
        foreach ($value as $child) if (is_array($child)) $this->coordinates($child, $points);
    }

    private function geometryIntersectsBbox(array $geometry, array $bbox): bool
    {
        $points = []; $this->coordinates($geometry['coordinates'] ?? [], $points);
        if (!$points) return false;
        [$south, $west, $north, $east] = $bbox;
        $longitudes = array_column($points, 0); $latitudes = array_column($points, 1);
        return max($longitudes) >= $west && min($longitudes) <= $east
            && max($latitudes) >= $south && min($latitudes) <= $north;
    }
}
