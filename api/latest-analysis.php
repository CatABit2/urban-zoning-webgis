<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../services/BoundaryService.php';

$db = db(); $run = $db->query('SELECT id, created_at, osm_summary_json FROM analysis_runs ORDER BY id DESC LIMIT 1')->fetch_assoc();
if (!$run) respond(['run'=>null, 'feature_collection'=>['type'=>'FeatureCollection','features'=>[]]]);
$rows = $db->query('SELECT scores_json, metrics_json, recommendation_json, project_json, existing_condition_json, constraints_json, scenario_json, layout_json, geometry_json FROM analysis_cells WHERE analysis_run_id=' . (int)$run['id']);
$features = [];
while ($row = $rows->fetch_assoc()) {
    $result = json_decode($row['recommendation_json'], true);
    $layout = json_decode($row['layout_json'] ?? '{}',true) ?: [];
    $features[] = ['type'=>'Feature','geometry'=>json_decode($row['geometry_json'],true),'properties'=>['zone'=>$result['zone'],'score'=>$result['score'],'scores'=>json_decode($row['scores_json'],true),'metrics'=>json_decode($row['metrics_json'],true),'existing'=>json_decode($row['existing_condition_json'] ?? '{}',true) ?: ($layout['existing'] ?? []),'constraints'=>json_decode($row['constraints_json'] ?? '{}',true) ?: ($layout['constraints'] ?? []),'scenarios'=>json_decode($row['scenario_json'] ?? '{}',true) ?: ($layout['scenarios'] ?? []),'project'=>json_decode($row['project_json'] ?? '{}',true),'layout'=>$layout]];
}
$saved = $db->query("SELECT geometry_json FROM study_areas WHERE name='Area Studi Aktif' LIMIT 1")->fetch_assoc();
try { $boundary = $saved ? json_decode($saved['geometry_json'], true) : (new BoundaryService())->banjarmasin(); } catch (Throwable $error) { $boundary = null; }
respond(['run'=>$run,'feature_collection'=>['type'=>'FeatureCollection','features'=>$features], 'boundary'=>$boundary]);
