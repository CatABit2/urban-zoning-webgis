<?php
declare(strict_types=1);

final class FileCache
{
    private const DIRECTORY = __DIR__ . '/../storage/cache';

    public static function get(string $key, int $ttlSeconds, bool $allowStale = false): ?array
    {
        $file = self::file($key);
        if (!is_file($file)) return null;
        $content = json_decode((string)file_get_contents($file), true);
        if (!is_array($content) || !isset($content['saved_at'], $content['payload'])) return null;
        if (!$allowStale && time() - (int)$content['saved_at'] > $ttlSeconds) return null;
        return $content['payload'];
    }

    public static function put(string $key, array $payload): void
    {
        if (!is_dir(self::DIRECTORY)) mkdir(self::DIRECTORY, 0775, true);
        file_put_contents(self::file($key), json_encode(['saved_at'=>time(), 'payload'=>$payload]));
    }

    private static function file(string $key): string { return self::DIRECTORY . '/' . hash('sha256', $key) . '.json'; }
}
