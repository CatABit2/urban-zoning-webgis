<?php
declare(strict_types=1);

/**
 * DesignLayoutStorageService
 *
 * Menyimpan layout geometri ke database setelah AI generate.
 * Jadi layout di-lock: nggak berubah kalau review zonasi ulang,
 * nggak berubah kalau regenerate ulang.
 *
 * Tabel: design_layouts
 * - id
 * - zone_id (atau grid_id, sesuai cara kamu struktur data)
 * - scenario ('balanced', 'conservative', 'intensive')
 * - design_brief_id (ref ke design brief)
 * - geometry_features (JSON: new_buildings, green_spaces, roads, retention, pedestrian)
 * - created_at
 * - updated_at
 */
final class DesignLayoutStorageService
{
    public function __construct(private mysqli $db)
    {
    }

    /**
     * Simpan layout geometri hasil generate.
     */
    public function save(int $zoneId, string $scenario, array $geometryFeatures, array $designBrief = []): int
    {
        $stmt = $this->db->prepare("
            INSERT INTO design_layouts (zone_id, scenario, geometry_features, design_brief, created_at)
            VALUES (?, ?, ?, ?, NOW())
            ON DUPLICATE KEY UPDATE
                geometry_features = VALUES(geometry_features),
                design_brief = VALUES(design_brief),
                updated_at = NOW()
        ");

        if (!$stmt) {
            throw new RuntimeException('Gagal prepare query: ' . $this->db->error);
        }

        $featuresJson = json_encode($geometryFeatures, JSON_UNESCAPED_UNICODE);
        $briefJson = json_encode($designBrief, JSON_UNESCAPED_UNICODE);

        $stmt->bind_param('isss', $zoneId, $scenario, $featuresJson, $briefJson);
        if (!$stmt->execute()) {
            throw new RuntimeException('Gagal simpan layout: ' . $stmt->error);
        }

        $id = (int) $this->db->insert_id;
        $stmt->close();

        return $id;
    }

    /**
     * Ambil layout yang sudah disimpan (avoid regenerate).
     */
    public function get(int $zoneId, string $scenario): ?array
    {
        $stmt = $this->db->prepare("
            SELECT id, geometry_features, design_brief, created_at
            FROM design_layouts
            WHERE zone_id = ? AND scenario = ?
            ORDER BY created_at DESC
            LIMIT 1
        ");

        if (!$stmt) {
            return null;
        }

        $stmt->bind_param('is', $zoneId, $scenario);
        $stmt->execute();
        $result = $stmt->get_result();

        if ($result->num_rows === 0) {
            $stmt->close();
            return null;
        }

        $row = $result->fetch_assoc();
        $stmt->close();

        return [
            'id' => (int) $row['id'],
            'geometry_features' => json_decode($row['geometry_features'], true) ?? [],
            'design_brief' => json_decode($row['design_brief'], true) ?? [],
            'created_at' => $row['created_at'],
        ];
    }

    /**
     * Delete layout lama kalau perlu ulang (refresh).
     */
    public function delete(int $zoneId, string $scenario): bool
    {
        $stmt = $this->db->prepare("DELETE FROM design_layouts WHERE zone_id = ? AND scenario = ?");
        if (!$stmt) {
            return false;
        }

        $stmt->bind_param('is', $zoneId, $scenario);
        $result = $stmt->execute();
        $stmt->close();

        return $result;
    }
}
