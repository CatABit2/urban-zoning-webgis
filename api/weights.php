<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';

try {
    $db = db();
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $criteria = $db->query('SELECT id, code, name FROM criteria ORDER BY id')->fetch_all(MYSQLI_ASSOC);
        $zones = $db->query('SELECT id, code, name FROM zone_types ORDER BY id')->fetch_all(MYSQLI_ASSOC);
        $pairs = $db->query('SELECT zone_type_id, criterion_left_id, criterion_right_id, value FROM ahp_pairwise')->fetch_all(MYSQLI_ASSOC);
        respond(['criteria'=>$criteria,'zones'=>$zones,'pairs'=>$pairs,'weights'=>ahpWeights($db)]);
    }
    $input = body(); $zoneId = (int)($input['zone_type_id'] ?? 0); $pairs = $input['pairs'] ?? [];
    if (!$zoneId || !is_array($pairs)) respond(['error'=>'Data bobot tidak valid.'],422);
    $db->begin_transaction();
    $stmt = $db->prepare('UPDATE ahp_pairwise SET value=? WHERE zone_type_id=? AND criterion_left_id=? AND criterion_right_id=?');
    foreach ($pairs as $pair) {
        $value = (float)$pair['value']; $left = (int)$pair['left']; $right = (int)$pair['right'];
        if ($value < (1 / 9) || $value > 9) throw new InvalidArgumentException('Nilai perbandingan AHP harus 1/9 sampai 9.');
        $stmt->bind_param('diii',$value,$zoneId,$left,$right); $stmt->execute();
    }
    ahpWeights($db); $db->commit(); respond(['message'=>'Bobot tersimpan dan konsisten.','weights'=>ahpWeights($db)]);
} catch (Throwable $e) { if (isset($db)) $db->rollback(); respond(['error'=>$e->getMessage()],422); }
