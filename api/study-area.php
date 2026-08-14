<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';

try {
    $db = db();
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $row = $db->query("SELECT geometry_json FROM study_areas WHERE name='Area Studi Aktif' LIMIT 1")->fetch_assoc();
        respond(['boundary' => $row ? json_decode($row['geometry_json'], true) : null]);
    }
    if ($_SERVER['REQUEST_METHOD'] === 'DELETE') {
        // Satu proyek memakai satu area studi aktif. Saat area dihapus, hasil
        // analisisnya tidak boleh tersisa dan muncul kembali setelah refresh.
        $db->begin_transaction();
        $db->query('DELETE FROM analysis_runs');
        $db->query("DELETE FROM study_areas WHERE name='Area Studi Aktif'");
        $db->commit();
        respond(['message'=>'Area studi dihapus.']);
    }
    $input = body(); $boundary = $input['boundary'] ?? null;
    $type = $boundary['geometry']['type'] ?? '';
    if (($boundary['type'] ?? '') !== 'Feature' || !in_array($type, ['Polygon','MultiPolygon'], true)) respond(['error'=>'Gambar satu polygon area studi terlebih dahulu.'], 422);
    $geometry = json_encode($boundary);
    $stmt = $db->prepare("INSERT INTO study_areas (name, geometry_json) VALUES ('Area Studi Aktif', ?) ON DUPLICATE KEY UPDATE geometry_json=VALUES(geometry_json), updated_at=CURRENT_TIMESTAMP");
    $stmt->bind_param('s', $geometry); $stmt->execute();
    respond(['message'=>'Area studi tersimpan.','boundary'=>$boundary]);
} catch (Throwable $error) { respond(['error'=>$error->getMessage()],422); }
