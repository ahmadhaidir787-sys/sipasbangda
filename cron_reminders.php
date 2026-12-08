<?php
declare(strict_types=1);

/**
 * Script Pengingat Otomatis (Cron / Background Job)
 * SIPAS-BANGDA - Ditjen Bina Pembangunan Daerah
 *
 * Cara eksekusi via CLI / Task Scheduler:
 *   php cron_reminders.php
 *
 * Atau dapat dipanggil via web oleh Super Admin (atau dengan key rahasia).
 */

require_once __DIR__ . '/includes/bootstrap.php';

$isCli = (php_sapi_name() === 'cli');

// Jika dijalankan via web browser, pastikan user login atau memiliki token akses dari environment variable
if (!$isCli) {
    $token = (string)($_GET['token'] ?? '');
    $cronSecret = (string)(getenv('SIPAS_CRON_REMINDER_TOKEN') ?: '');
    $validToken = ($cronSecret !== '' && $token !== '' && hash_equals($cronSecret, $token));

    if (!$validToken && !is_logged_in()) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        exit("Akses ditolak. Jalankan via CLI atau login sebagai petugas berwenang.\n");
    }
}

$startTime = microtime(true);
$timestamp = date('Y-m-d H:i:s');

try {
    $stats = check_and_generate_reminders($pdo);
    $elapsed = round(microtime(true) - $startTime, 3);

    $logOutput = sprintf(
        "[%s] SIPAS-BANGDA PENGINGAT OTOMATIS SELESAI (%s detik)\n" .
        " - Disposisi Terlambat (Overdue) Terdeteksi  : %d item\n" .
        " - Disposisi Mendekati Batas Waktu Terdeteksi: %d item\n" .
        " - Surat Eksternal Belum Didisposisi Terdeteksi  : %d item\n" .
        " - Surat Internal Menunggu Verifikasi          : %d item\n" .
        " - Notifikasi Pengingat Baru Diterbitkan     : %d notifikasi\n",
        $timestamp,
        $elapsed,
        $stats['overdue_items'],
        $stats['due_soon_items'],
        $stats['pending_disposisi_items'],
        $stats['pending_review_items'],
        $stats['new_notifications_created']
    );

    // Catat ke audit log bila ada session atau sistem
    if (isset($_SESSION['user']['id'])) {
        audit_log($pdo, 'TRIGGER_REMINDERS', 'system_cron', null, $stats);
    }

    if ($isCli) {
        echo $logOutput;
    } else {
        if (isset($_GET['redirect']) && $_GET['redirect'] === '1') {
            redirect_with('notifikasi.php', 'ok', sprintf(
                'Sinkronisasi pengingat berhasil. %d notifikasi baru diterbitkan (%d terlambat, %d mendekati deadline).',
                $stats['new_notifications_created'],
                $stats['overdue_items'],
                $stats['due_soon_items']
            ));
        }
        header('Content-Type: text/plain; charset=utf-8');
        echo $logOutput;
    }
} catch (Throwable $e) {
    $errMsg = sprintf("[%s] ERROR PENGINGAT OTOMATIS: %s\n", $timestamp, $e->getMessage());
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

