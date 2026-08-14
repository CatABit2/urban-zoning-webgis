<?php
declare(strict_types=1);

/**
 * api/design-layout.php
 *
 * Endpoint untuk generate design layout 2D rapi dari zone + scenario.
 *
 * Flow:
 * 1. User upload zone polygon + scenario
 * 2. Check DB: apakah layout sudah ada? Kalau ya, return dari cache (fast)
 * 3. Kalau belum: AI generate design brief + geometri → simpan → return
 *
 * POST /api/design-layout.php
 * {
 *   "zone": {...GeoJSON Feature...},
 *   "scenario": "balanced|conservative|intensive",
 *   "important_places": [...],
 *   "protected_corridors": [...],
 *   "study_context": {...},
 *   "force_regenerate": false  // kalau true, ignore cache
 * }
 */
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../services/AiPlanningService.php';
require_once __DIR__ . '/../lib/DesignLayoutGeometryService.php';
require_once __DIR__ . '/../lib/DesignLayoutStorageService.php';

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        respond(['error' => 'Gunakan POST.'], 405);
    }

    $input = body();
    $zone = $input['zone'] ?? [];
    $scenario = (string) ($input['scenario'] ?? DEFAULT_SCENARIO);
    $forceRegen = (bool) ($input['force_regenerate'] ?? false);
    $places = $input['important_places'] ?? [];
    $corridors = $input['protected_corridors'] ?? [];
    $studyContext = $input['study_context'] ?? [];

    // Validasi zona
    if (($zone['type'] ?? '') !== 'Feature' || !in_array($zone['geometry']['type'] ?? '', ['Polygon', 'MultiPolygon'], true)) {
        respond(['error' => 'Zone harus Feature dengan Polygon/MultiPolygon.'], 422);
    }
    if (!in_array($scenario, ['balanced', 'conservative', 'intensive'], true)) {
        $scenario = DEFAULT_SCENARIO;
    }

    // Simulasi zone_id (dalam real implementation, ini dari DB grid/tile)
    $zoneId = crc32(json_encode($zone['geometry'])) & 0x7FFFFFFF;

    // Cek cache di DB
    $storage = new DesignLayoutStorageService(db());
    if (!$forceRegen) {
        $cached = $storage->get($zoneId, $scenario);
        if ($cached !== null) {
            respond([
                'success' => true,
                'layout' => $cached['geometry_features'],
                'design_brief' => $cached['design_brief'],
                'from_cache' => true,
                'cache_age_seconds' => time() - strtotime($cached['created_at']),
            ]);
        }
    }

    // Generate design brief dari AI
    $startTime = microtime(true);
    $aiService = new AiPlanningService();

    // 1. Review zonasi (AI validate terhadap aset penting)
    $review = $aiService->reviewZoning($zone, $places, $corridors, $scenario, $studyContext);

    // 2. Design brief (AI detailed program & site structure)
    $designBrief = $aiService->design($zone, $scenario, $review, $places, $corridors, $studyContext);

    // 3. Generate geometri 2D rapi dari design brief
    $geometryFeatures = DesignLayoutGeometryService::generate($zone, $designBrief);

    $elapsedTime = microtime(true) - $startTime;

    // 4. Simpan ke DB untuk cache
    $storage->save($zoneId, $scenario, $geometryFeatures, $designBrief);

    // 5. Return hasil
    respond([
        'success' => true,
        'layout' => $geometryFeatures,
        'design_brief' => $designBrief,
        'zoning_review' => $review,
        'from_cache' => false,
        'generation_time_seconds' => round($elapsedTime, 2),
    ]);

} catch (InvalidArgumentException $e) {
    respond(['error' => $e->getMessage()], 422);
} catch (RuntimeException $e) {
    respond(['error' => $e->getMessage()], 500);
} catch (Throwable $e) {
    respond(['error' => 'Server error: ' . $e->getMessage()], 500);
}
