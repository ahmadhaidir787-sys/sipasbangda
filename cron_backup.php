<?php
declare(strict_types=1);

/**
 * Script Pencadangan Database Berkala (Cron / Task Scheduler Job)
 * SIPAS-BANGDA - Ditjen Bina Pembangunan Daerah
 *
 * Cara Eksekusi Terjadwal (Windows Task Scheduler / Linux crontab):
 *   php C:\xampp\htdocs\sipasbangda\cron_backup.php
 */

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/backup_service.php';

$isCli = (php_sapi_name() === 'cli');

// Validasi akses jika dipanggil via web
if (!$isCli) {
    $token = (string)($_GET['token'] ?? '');
    $cronSecret = (string)(getenv('SIPAS_CRON_BACKUP_TOKEN') ?: '');
    $validToken = ($cronSecret !== '' && $token !== '' && hash_equals($cronSecret, $token));
    if (!$validToken && !has_role('SUPER_ADMIN')) {
        http_response_code(403);
        exit("Akses ditolak. Jalankan via CLI atau login sebagai Super Admin.\n");
    }
}

$start = microtime(true);
$timestamp = date('Y-m-d H:i:s');

try {
    // 1. Lakukan backup database
    $backupResult = create_database_backup($pdo, 'Pencadangan otomatis terjadwal (Cron)');

    // 2. Bersihkan file cadangan yang lebih tua dari 30 hari (Retention Policy)
    $cleanedCount = clean_old_backups(30);

    $duration = round(microtime(true) - $start, 2);

    $logOutput = sprintf(
        "[%s] SIPAS-BANGDA PENCADANGAN DATABASE BERKALA SUKSES (%s detik)\n" .
        " - Berkas Cadangan : %s\n" .
        " - Ukuran Berkas   : %s (%d bytes)\n" .
        " - Checksum SHA256 : %s\n" .
        " - Jumlah Tabel    : %d tabel\n" .
        " - Jumlah Baris    : %d baris data\n" .
        " - Rotasi Cadangan : %d berkas lama (> 30 hari) dibersihkan\n",
        $timestamp,
        $duration,
        $backupResult['filename'],
        $backupResult['size_human'],
        $backupResult['size_bytes'],
        $backupResult['sha256'],
        $backupResult['tables_count'],
        $backupResult['rows_count'],
        $cleanedCount
    );

    if ($isCli) {
        echo $logOutput;
    } else {
        header('Content-Type: text/plain; charset=utf-8');
        echo $logOutput;
    }
} catch (Throwable $e) {
    $errMsg = sprintf("[%s] ERROR PENCADANGAN DATABASE: %s\n", $timestamp, $e->getMessage());
    if ($isCli) {
        fwrite(STDERR, $errMsg);
        exit(1);
    } else {
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
        echo $errMsg;
        exit;
    }
}

