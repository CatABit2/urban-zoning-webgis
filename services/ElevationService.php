<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../lib/HttpClient.php';

final class ElevationService
{
    public function fetch(array $cells): array
    {
        $result = [];
        foreach (array_chunk($cells, 80) as $chunk) {
            $lat = implode(',', array_map(fn($cell) => (string)$cell['lat'], $chunk));
            $lon = implode(',', array_map(fn($cell) => (string)$cell['lon'], $chunk));
            $json = HttpClient::getJson(ELEVATION_URL . '?latitude=' . rawurlencode($lat) . '&longitude=' . rawurlencode($lon));
            foreach (($json['elevation'] ?? []) as $index => $elevation) $result[] = (float)$elevation;
        }
        if (count($result) !== count($cells)) throw new RuntimeException('Data elevasi tidak lengkap.');
        return $result;
    }
}
