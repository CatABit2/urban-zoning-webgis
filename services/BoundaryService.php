<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../lib/HttpClient.php';
require_once __DIR__ . '/../lib/FileCache.php';

final class BoundaryService
{
    public function banjarmasin(): array
    {
        $cacheKey = 'batas-kota-banjarmasin-v1';
        $cached = FileCache::get($cacheKey, 60 * 60 * 24 * 30);
        if ($cached) return $cached;
        try {
            $url = NOMINATIM_URL . '?' . http_build_query([
                'q' => 'Kota Banjarmasin, Kalimantan Selatan, Indonesia',
                'format' => 'geojson', 'polygon_geojson' => 1, 'limit' => 1,
            ]);
            $data = HttpClient::getJson($url);
            $feature = $data['features'][0] ?? null;
            if (!$feature || !in_array($feature['geometry']['type'] ?? '', ['Polygon', 'MultiPolygon'], true)) throw new RuntimeException('Polygon batas Kota Banjarmasin tidak ditemukan.');
            FileCache::put($cacheKey, $feature);
            return $feature;
        } catch (Throwable $error) {
            $stale = FileCache::get($cacheKey, 1, true);
            if ($stale) return $stale;
            throw new RuntimeException('Batas kota belum dapat diambil. Coba lagi beberapa menit atau gunakan koneksi internet lain.');
        }
    }
}
