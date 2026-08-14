<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

function db(): mysqli
{
    static $connection = null;
    if ($connection instanceof mysqli) return $connection;

    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    try {
        $connection = new mysqli('localhost', 'root', '', 'zonasikota');
        $connection->set_charset('utf8mb4');
    } catch (mysqli_sql_exception $error) {
        throw new RuntimeException('Database zonasikota belum siap. Impor database.sql melalui phpMyAdmin. Detail: ' . $error->getMessage());
    }
    return $connection;
}
