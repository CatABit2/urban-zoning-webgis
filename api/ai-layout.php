<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../services/AiPlanningService.php';

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(['error' => 'Gunakan metode POST.'], 405);
    $input = body();
    $zone = $input['zone'] ?? [];
    if (($zone['type'] ?? '') !== 'Feature' || !in_array($zone['geometry']['type'] ?? '', ['Polygon','MultiPolygon'], true)) {
        respond(['error' => 'Zona yang dipilih tidak valid.'], 422);
    }
    $scenario = (string)($input['scenario'] ?? DEFAULT_SCENARIO);
    if (!in_array($scenario, ['balanced','conservative','intensive'], true)) $scenario = DEFAULT_SCENARIO;
    $review = is_array($input['review'] ?? null) ? $input['review'] : [];
    $places = is_array($input['important_places'] ?? null) ? $input['important_places'] : [];
    $corridors = is_array($input['protected_corridors'] ?? null) ? $input['protected_corridors'] : [];
    $studyContext = is_array($input['study_context'] ?? null) ? $input['study_context'] : [];
    respond(['plan' => (new AiPlanningService())->design($zone, $scenario, $review, $places, $corridors, $studyContext)]);
} catch (Throwable $error) {
    respond(['error' => $error->getMessage()], 422);
}
