<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../services/OsmService.php';
require_once __DIR__ . '/../services/SpatialScorer.php';

try {
    $input = body(); $boundary = $input['boundary'] ?? null;
    if (($boundary['type'] ?? '') !== 'Feature' || !in_array($boundary['geometry']['type'] ?? '', ['Polygon','MultiPolygon'], true)) respond(['error'=>'Area studi belum valid.'],422);
    $source = $input['data_source'] ?? 'offline';
    if (!in_array($source, ['online', 'offline'], true)) respond(['error'=>'Sumber data tidak valid.'],422);
    $osm = (new OsmService())->collect(SpatialScorer::bboxFromBoundary($boundary['geometry']), $source === 'offline');
    respond([
        'roads'=>['type'=>'FeatureCollection','features'=>$osm['road_lines'] ?? []],
        'railways'=>['type'=>'FeatureCollection','features'=>$osm['rail_lines'] ?? []],
        'water'=>['type'=>'FeatureCollection','features'=>$osm['water_features'] ?? []],
        'labels'=>['type'=>'FeatureCollection','features'=>$osm['labels'] ?? []],
        // Footprint bangunan ditampilkan langsung dari PMTiles. Mengirim
        // buildings.geojson Kalimantan ke browser akan membuat API sangat berat.
        'buildings'=>['type'=>'FeatureCollection','features'=>[]],
    ]);
} catch (Throwable $error) { respond(['error'=>$error->getMessage()],500); }
