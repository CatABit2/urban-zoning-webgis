<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../services/OsmService.php';
require_once __DIR__ . '/../services/ElevationService.php';
require_once __DIR__ . '/../services/SpatialScorer.php';
require_once __DIR__ . '/../services/BoundaryService.php';
require_once __DIR__ . '/../services/UrbanLayoutService.php';
require_once __DIR__ . '/../services/ExistingBuildingService.php';
require_once __DIR__ . '/../services/ConstraintService.php';
require_once __DIR__ . '/../services/ScenarioService.php';
require_once __DIR__ . '/../services/LayoutGeometryService.php';

try {
    $input = body(); $size = (int)($input['grid_size'] ?? 1000);
    if ($size < MIN_GRID_SIZE_METERS || $size > MAX_GRID_SIZE_METERS) respond(['error' => 'Ukuran grid harus 400-1500 meter.'], 422);
    $boundary = $input['boundary'] ?? (new BoundaryService())->banjarmasin();
    if (($boundary['type'] ?? '') !== 'Feature' || !in_array($boundary['geometry']['type'] ?? '', ['Polygon','MultiPolygon'], true)) throw new RuntimeException('Area studi belum valid.');
    $bbox = SpatialScorer::bboxFromBoundary($boundary['geometry']);
    $units = $input['planning_units'] ?? null;
    $cells = is_array($units) ? SpatialScorer::cellsFromPlanningUnits($units, $boundary) : SpatialScorer::createGrid($bbox, $size, $boundary);
    if (!$cells) throw new RuntimeException('Tidak ada grid di dalam batas Kota Banjarmasin.');
    $elevation = (new ElevationService())->fetch($cells);
    foreach ($cells as $i => &$cell) $cell['elevation'] = $elevation[$i]; unset($cell);
    $source = $input['data_source'] ?? 'offline';
    if (!in_array($source, ['online', 'offline'], true)) throw new RuntimeException('Sumber data tidak valid.');
    $osm = (new OsmService())->collect($bbox, $source === 'offline');
    $cells = SpatialScorer::attachScores($cells, $osm);
    $weights = ahpWeights(db());
    $db = db();
    $stmt = $db->prepare('INSERT INTO analysis_runs (grid_size_m, bbox_json, osm_summary_json) VALUES (?, ?, ?)');
    $bboxJson = json_encode($bbox); $summary = json_encode(array_map('count', $osm)); $stmt->bind_param('iss', $size, $bboxJson, $summary); $stmt->execute(); $runId = $db->insert_id;
    $insert = $db->prepare('INSERT INTO analysis_cells (analysis_run_id, row_no, col_no, latitude, longitude, elevation_m, scores_json, metrics_json, recommendation_json, project_json, existing_condition_json, constraints_json, scenario_json, layout_json, layout_geometry_json, geometry_json) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $features = [];
    foreach ($cells as $cell) {
        $baseRecommendation = SpatialScorer::recommend($cell['scores'], $weights);
        $cell['metrics']['safe'] = $cell['scores']['keamanan_lingkungan'] ?? 0;
        $existing = ExistingBuildingService::analyze($cell, $osm['building_features'] ?? []);
        $constraints = ConstraintService::analyze($existing, $cell['metrics']);
        $scenarios = ScenarioService::create($baseRecommendation['zone'], $existing, $constraints);
        $project = SpatialScorer::recommendProject($cell['scores'], $cell['metrics']);
        $layout = UrbanLayoutService::generate($baseRecommendation['zone'], $existing, $constraints, $cell['geometry']);
        $layout['existing'] = $existing;
        $layout['constraints'] = $constraints;
        $layout['geometry'] = LayoutGeometryService::generate($existing, $constraints);
        $layout['scenarios'] = $scenarios;
        $recommendation = [
            'zone' => $baseRecommendation['zone'],
            'score' => $baseRecommendation['score'],
            'all' => $baseRecommendation['all'],
        ];
        $scores = json_encode($cell['scores']); $metrics = json_encode($cell['metrics']); $result = json_encode($recommendation); $projectJson = json_encode($project); $existingJson=json_encode($existing); $constraintsJson=json_encode($constraints); $scenarioJson=json_encode($scenarios); $layoutJson = json_encode($layout); $layoutGeometryJson=json_encode($layout['geometry']); $geometry = json_encode($cell['geometry']);
        $insert->bind_param('iiidddssssssssss', $runId, $cell['row'], $cell['col'], $cell['lat'], $cell['lon'], $cell['elevation'], $scores, $metrics, $result, $projectJson, $existingJson, $constraintsJson, $scenarioJson, $layoutJson, $layoutGeometryJson, $geometry); $insert->execute();
        $features[] = ['type'=>'Feature','geometry'=>json_decode($geometry, true),'properties'=>['zone'=>$recommendation['zone'],'score'=>$recommendation['score'],'scores'=>$cell['scores'],'metrics'=>$cell['metrics'],'existing'=>$existing,'constraints'=>$constraints,'scenarios'=>$scenarios,'project'=>$project,'layout'=>$layout]];
    }
    respond(['run_id'=>$runId, 'feature_collection'=>['type'=>'FeatureCollection','features'=>$features], 'boundary'=>$boundary, 'roads'=>['type'=>'FeatureCollection','features'=>$osm['road_lines'] ?? []], 'railways'=>['type'=>'FeatureCollection','features'=>$osm['rail_lines'] ?? []], 'buildings'=>['type'=>'FeatureCollection','features'=>$osm['building_features'] ?? []], 'labels'=>['type'=>'FeatureCollection','features'=>$osm['labels'] ?? []], 'osm_summary'=>array_map('count',$osm), 'weights'=>$weights]);
} catch (Throwable $e) { respond(['error'=>$e->getMessage()], 500); }
