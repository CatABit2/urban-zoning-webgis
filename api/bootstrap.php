<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../lib/Ahp.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../services/AiPlanningService.php';
require_once __DIR__ . '/../lib/DesignLayoutGeometryService.php';  // ← ADD THIS
require_once __DIR__ . '/../lib/DesignLayoutStorageService.php';  

function respond(array $data, int $status = 200): never { http_response_code($status); echo json_encode($data); exit; }
function body(): array { $data = json_decode(file_get_contents('php://input'), true); return is_array($data) ? $data : $_POST; }

function ahpWeights(mysqli $db): array
{
    $criteria = [];
    $rows = $db->query('SELECT id, code FROM criteria ORDER BY id');
    while ($row = $rows->fetch_assoc()) $criteria[(int)$row['id']] = $row['code'];
    $zones = [];
    $zoneRows = $db->query('SELECT id, code FROM zone_types ORDER BY id');
    while ($zone = $zoneRows->fetch_assoc()) {
        $ids = array_keys($criteria); $matrix = array_fill(0, count($ids), array_fill(0, count($ids), 1.0));
        $pairs = $db->query('SELECT criterion_left_id, criterion_right_id, value FROM ahp_pairwise WHERE zone_type_id=' . (int)$zone['id']);
        while ($pair = $pairs->fetch_assoc()) {
            $left = array_search((int)$pair['criterion_left_id'], $ids, true); $right = array_search((int)$pair['criterion_right_id'], $ids, true);
            $matrix[$left][$right] = (float)$pair['value']; $matrix[$right][$left] = 1 / (float)$pair['value'];
        }
        $result = Ahp::calculate($matrix);
        if ($result['cr'] > 0.1) throw new RuntimeException('Bobot AHP ' . $zone['code'] . ' belum konsisten.');
        foreach ($ids as $index => $id) $zones[$zone['code']][$criteria[$id]] = $result['weights'][$index];
    }
    return $zones;
}
