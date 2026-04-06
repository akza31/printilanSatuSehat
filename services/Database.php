<?php

class Database
{
    private static array $connections = [];

    public static function connect(string $key): mysqli
    {
        if (isset(self::$connections[$key])) {
            return self::$connections[$key];
        }

        $config = require __DIR__ . '/../conpig/database.php';

        if (!isset($config[$key])) {
            throw new Exception("Konfigurasi database {$key} tidak ditemukan");
        }

        $db = $config[$key];

        $conn = new mysqli(
            $db['host'],
            $db['user'],
            $db['pass'],
            $db['name']
        );

        if ($conn->connect_error) {
            throw new Exception("Koneksi {$key} gagal: " . $conn->connect_error);
        }

        $conn->set_charset('utf8mb4');

        self::$connections[$key] = $conn;
        return $conn;
    }
}
