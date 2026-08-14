<?php
declare(strict_types=1);

final class HttpClient
{
    public static function postJson(string $url, array $payload, array $headers = []): array
    {
        $curl = curl_init($url);
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($body === false) throw new RuntimeException('Payload JSON tidak dapat dibuat.');
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 180,
            CURLOPT_HTTPHEADER => array_merge(['Accept: application/json', 'Content-Type: application/json', 'User-Agent: ZonasiKota/1.0'], $headers),
        ]);
        $response = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $error = curl_error($curl);
        curl_close($curl);
        if ($response === false || $status >= 400) {
            $detail = '';
            $decoded = is_string($response) ? json_decode($response, true) : null;
            if (is_array($decoded)) $detail = trim((string)($decoded['error']['message'] ?? ''));
            // Pesan Google menjelaskan apakah model, kunci, kuota, atau format
            // request yang ditolak. Jangan tampilkan body mentah karena dapat
            // memuat informasi teknis yang tidak perlu.
            throw new RuntimeException('Gemini menolak permintaan (HTTP ' . $status . '): ' . ($detail !== '' ? mb_substr($detail, 0, 360) : ($error ?: 'Respons tidak tersedia.')));
        }
        $data = json_decode($response, true);
        if (!is_array($data)) throw new RuntimeException('Respons Gemini bukan JSON yang valid.');
        return $data;
    }

    public static function getJson(string $url): array
    {
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 90,
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'User-Agent: ZonasiKota/1.0'],
        ]);
        $body = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $error = curl_error($curl);
        curl_close($curl);
        if ($body === false || $status >= 400) throw new RuntimeException('Gagal mengambil data eksternal: ' . ($error ?: "HTTP $status"));
        $data = json_decode($body, true);
        if (!is_array($data)) throw new RuntimeException('Respons data eksternal tidak valid.');
        return $data;
    }

    public static function postFormJson(string $url, array $payload): array
    {
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($payload),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 150,
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'User-Agent: ZonasiKota/1.0'],
        ]);
        $body = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $error = curl_error($curl);
        curl_close($curl);
        if ($body === false || $status >= 400) throw new RuntimeException('Gagal mengambil data OSM: ' . ($error ?: "HTTP $status"));
        $data = json_decode($body, true);
        if (!is_array($data)) throw new RuntimeException('Respons OSM tidak valid.');
        return $data;
    }
}
