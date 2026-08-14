<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../services/AiPlanningService.php';
require_once __DIR__ . '/../services/UrbanLayoutService.php';

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(['error'=>'Gunakan metode POST.'],405);
    $input = body(); $zone = $input['zone'] ?? [];
    if (($zone['type'] ?? '') !== 'Feature' || !in_array($zone['geometry']['type'] ?? '', ['Polygon','MultiPolygon'], true)) respond(['error'=>'Zona yang dipilih tidak valid.'],422);
    $scenario = (string)($input['scenario'] ?? DEFAULT_SCENARIO);
    if (!in_array($scenario, ['balanced','conservative','intensive'], true)) $scenario = DEFAULT_SCENARIO;
    $places = is_array($input['important_places'] ?? null) ? $input['important_places'] : [];
    $corridors = is_array($input['protected_corridors'] ?? null) ? $input['protected_corridors'] : [];
    $studyContext = is_array($input['study_context'] ?? null) ? $input['study_context'] : [];
    $review = (new AiPlanningService())->reviewZoning($zone, $places, $corridors, $scenario, $studyContext);
    $properties = $zone['properties'] ?? [];
    $layout = UrbanLayoutService::generate($review['recommended_zone'], $properties['existing'] ?? [], $properties['constraints'] ?? [], $zone['geometry']);
    respond(['review'=>$review,'layout'=>$layout]);
} catch (Throwable $error) { respond(['error'=>$error->getMessage()],422); }
