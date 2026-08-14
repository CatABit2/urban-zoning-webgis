<?php
declare(strict_types=1);

const APP_NAME = 'ZonasiKota';
const OVERPASS_URLS = [
    'https://overpass-api.de/api/interpreter',
    'https://overpass.kumi.systems/api/interpreter',
];
const ELEVATION_URL = 'https://api.open-meteo.com/v1/elevation';
const NOMINATIM_URL = 'https://nominatim.openstreetmap.org/search';
const MAX_GRID_SIZE_METERS = 1500;
const MIN_GRID_SIZE_METERS = 400;
const OSM_CACHE_SECONDS = 21600; // 6 jam
const LOCAL_OSM_DATA_DIR = __DIR__ . '/../data/osm_banjarmasin';
const BUILDING_ANALYSIS_ENABLED = true;
// Hindari PHP Laragon memuat GeoJSON bangunan berukuran provinsi.
const LOCAL_BUILDING_MAX_BYTES = 33554432; // 32 MB
const BUILDING_MIN_AREA_M2 = 12.0;
const RIVER_BUFFER_METERS = 20;
const RAILWAY_BUFFER_METERS = 15;
const DEFAULT_SCENARIO = 'balanced';

/*
 * Kunci layanan eksternal hanya dibaca dari .env lokal atau environment
 * server. Jangan pernah menyimpannya di source code, database, atau browser.
 */
function appEnv(string $key, string $default = ''): string
{
    $environment = getenv($key);
    if ($environment !== false && $environment !== '') return (string) $environment;
    static $values = null;
    if ($values === null) {
        $values = [];
        $path = __DIR__ . '/../.env';
        if (is_file($path)) {
            foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                $line = trim($line);
                if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) continue;
                [$name, $value] = explode('=', $line, 2);
                $values[trim($name)] = trim($value, " \t\n\r\0\x0B\"");
            }
        }
    }
    return $values[$key] ?? $default;
}

const GEMINI_API_BASE = 'https://generativelanguage.googleapis.com/v1beta/models';
