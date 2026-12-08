<?php
// Konfigurasi database: prioritaskan config/database.local.php atau environment variables,
// lalu fallback ke pengaturan lokal XAMPP untuk pengembangan.
$localOverride = __DIR__ . '/database.local.php';
if (is_file($localOverride)) {
    return require $localOverride;
}

return [
    'host' => getenv('DB_HOST') ?: '127.0.0.1',
    'port' => getenv('DB_PORT') ?: '3306',
    'database' => getenv('DB_NAME') ?: 'db_administrasi_surat',
    'username' => getenv('DB_USER') ?: 'root',
    'password' => getenv('DB_PASS') !== false ? (string)getenv('DB_PASS') : '',
    'charset' => 'utf8mb4',
];
