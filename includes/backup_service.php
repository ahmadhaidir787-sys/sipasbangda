<?php
declare(strict_types=1);

/**
 * Layanan Pencadangan dan Pemulihan Database (Backup & Restore Engine)
 * SIPAS-BANGDA - Ditjen Bina Pembangunan Daerah
 */

function get_backup_dir(): string {
    $dir = __DIR__ . '/../storage/backups';
    if (!is_dir($dir)) {
        mkdir($dir, 0750, true);
    }
    $htaccess = $dir . '/.htaccess';
    if (!is_file($htaccess)) {
        file_put_contents($htaccess, "Require all denied\nDeny from all\n");
    }
    return realpath($dir) ?: $dir;
}

/**
 * Membuat cadangan database (dump SQL) murni menggunakan PDO PHP Native.
 */
function create_database_backup(PDO $pdo, ?string $customNote = null): array {
    $backupDir = get_backup_dir();
    $timestamp = date('Ymd_His');
    $filename  = sprintf('backup_sipasbangda_%s.sql', $timestamp);
    $filePath  = $backupDir . '/' . $filename;

    $tables = $pdo->query('SHOW FULL TABLES WHERE Table_type = "BASE TABLE"')->fetchAll(PDO::FETCH_COLUMN);

    $fp = fopen($filePath, 'w');
    if (!$fp) {
        throw new RuntimeException('Tidak dapat membuat berkas backup di folder penyimpanan.');
    }

    $dbVersion = $pdo->getAttribute(PDO::ATTR_SERVER_VERSION);
    $currentUser = $_SESSION['user']['username'] ?? 'SYSTEM_CRON';

    // Header Dump SQL
    fwrite($fp, "-- ============================================================\n");
    fwrite($fp, "-- SIPAS-BANGDA - CADANGAN DATABASE SISTEM PERSURATAN TERPUSAT\n");
    fwrite($fp, "-- Ditjen Bina Pembangunan Daerah - Kementerian Dalam Negeri\n");
    fwrite($fp, "-- Tanggal Pembuatan : " . date('Y-m-d H:i:s') . " WIB\n");
    fwrite($fp, "-- Dibuat Oleh       : " . $currentUser . "\n");
    if ($customNote) {
        fwrite($fp, "-- Catatan Backup    : " . str_replace(["\r", "\n"], ' ', $customNote) . "\n");
    }
    fwrite($fp, "-- Server MySQL      : " . $dbVersion . "\n");
    fwrite($fp, "-- ============================================================\n\n");

    fwrite($fp, "SET NAMES utf8mb4;\n");
    fwrite($fp, "SET time_zone = '+07:00';\n");
    fwrite($fp, "SET FOREIGN_KEY_CHECKS = 0;\n");
    fwrite($fp, "SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';\n\n");

    $totalRows = 0;
    $tablesCount = 0;

    foreach ($tables as $table) {
        $tablesCount++;
        // Struktur Tabel
        fwrite($fp, "-- ------------------------------------------------------------\n");
        fwrite($fp, "-- Struktur Tabel: `{$table}`\n");
        fwrite($fp, "-- ------------------------------------------------------------\n");
        fwrite($fp, "DROP TABLE IF EXISTS `{$table}`;\n");

        $createRow = $pdo->query("SHOW CREATE TABLE `{$table}`")->fetch(PDO::FETCH_NUM);
        if ($createRow && isset($createRow[1])) {
            fwrite($fp, $createRow[1] . ";\n\n");
        }

        // Data Tabel
        $rowCountStmt = $pdo->query("SELECT COUNT(*) FROM `{$table}`");
        $rowCount = (int)$rowCountStmt->fetchColumn();

        if ($rowCount > 0) {
            fwrite($fp, "-- Data Tabel: `{$table}` (Total {$rowCount} baris)\n");

            // Ambil kolom
            $colStmt = $pdo->query("SHOW COLUMNS FROM `{$table}`");
            $cols = $colStmt->fetchAll(PDO::FETCH_COLUMN);
            $colList = implode('`, `', $cols);

            $dataStmt = $pdo->query("SELECT * FROM `{$table}`");
            $batch = [];
            $batchSize = 100;

            while ($row = $dataStmt->fetch(PDO::FETCH_NUM)) {
                $totalRows++;
                $quotedVals = [];
                foreach ($row as $val) {
                    if ($val === null) {
                        $quotedVals[] = 'NULL';
                    } else {
                        $quotedVals[] = $pdo->quote((string)$val);
                    }
                }
                $batch[] = '(' . implode(', ', $quotedVals) . ')';

                if (count($batch) >= $batchSize) {
                    fwrite($fp, "INSERT INTO `{$table}` (`{$colList}`) VALUES\n" . implode(",\n", $batch) . ";\n");
                    $batch = [];
                }
            }

            if (!empty($batch)) {
                fwrite($fp, "INSERT INTO `{$table}` (`{$colList}`) VALUES\n" . implode(",\n", $batch) . ";\n");
            }
            fwrite($fp, "\n");
        }
    }

    fwrite($fp, "SET FOREIGN_KEY_CHECKS = 1;\n");
    fwrite($fp, "-- ============================================================\n");
    fwrite($fp, "-- SELESAI PENCADANGAN: {$tablesCount} Tabel, {$totalRows} Baris\n");
    fwrite($fp, "-- ============================================================\n");
    fclose($fp);

    $fileSize = (int)filesize($filePath);
    $sha256   = hash_file('sha256', $filePath);

    $result = [
        'filename'     => $filename,
        'filepath'     => $filePath,
        'size_bytes'   => $fileSize,
        'size_human'   => format_bytes($fileSize),
        'sha256'       => $sha256,
        'tables_count' => $tablesCount,
        'rows_count'   => $totalRows,
        'created_at'   => date('Y-m-d H:i:s'),
    ];

    if (isset($_SESSION['user']['id'])) {
        audit_log($pdo, 'BACKUP_DATABASE', 'system_backup', null, [
            'filename'     => $filename,
            'size'         => $result['size_human'],
            'sha256'       => $sha256,
            'tables_count' => $tablesCount,
        ]);
    }

    return $result;
}

/**
 * Memulihkan database dari berkas SQL dump cadangan.
 */
function restore_database_backup(PDO $pdo, string $filePath): array {
    if (!is_file($filePath)) {
        throw new RuntimeException('Berkas cadangan database tidak ditemukan.');
    }

    // Periksa apakah berkas berupa dump SQL SIPAS-BANGDA
    $head = file_get_contents($filePath, false, null, 0, 1000);
    if (!str_contains($head, 'SIPAS-BANGDA') && !str_contains($head, 'SET FOREIGN_KEY_CHECKS') && !str_contains($head, 'CREATE TABLE')) {
        throw new RuntimeException('Berkas SQL tidak dikenali sebagai format cadangan SIPAS-BANGDA yang valid.');
    }

    $startTime = microtime(true);
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0;');
    $pdo->exec('SET time_zone = "+07:00";');

    // Baca dan eksekusi query baris demi baris untuk efisiensi memori
    $handle = fopen($filePath, 'r');
    if (!$handle) {
        throw new RuntimeException('Tidak dapat membuka berkas SQL cadangan.');
    }

    $query = '';
    $executedQueries = 0;

    while (($line = fgets($handle)) !== false) {
        $trimmed = trim($line);
        // Lewati komentar dan baris kosong
        if ($trimmed === '' || str_starts_with($trimmed, '--') || str_starts_with($trimmed, '/*')) {
            continue;
        }

        $query .= $line;

        // Jika baris diakhiri titik koma, eksekusi query
        if (str_ends_with($trimmed, ';')) {
            try {
                $pdo->exec($query);
                $executedQueries++;
            } catch (Throwable $e) {
                // Catat log tapi lanjutkan jika ada drop table gagal
                error_log('Kesalahan baris restore SQL: ' . $e->getMessage() . ' | Query: ' . substr($query, 0, 120));
            }
            $query = '';
        }
    }
    fclose($handle);

    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1;');
    $elapsed = round(microtime(true) - $startTime, 2);

    if (isset($_SESSION['user']['id'])) {
        audit_log($pdo, 'RESTORE_DATABASE', 'system_backup', null, [
            'filename'         => basename($filePath),
            'queries_executed' => $executedQueries,
            'duration_seconds' => $elapsed,
        ]);
    }

    return [
        'queries_count' => $executedQueries,
        'duration'      => $elapsed,
        'filename'      => basename($filePath),
    ];
}

/**
 * Mengambil daftar seluruh berkas cadangan database yang tersimpan.
 */
function get_backup_files(): array {
    $dir = get_backup_dir();
    $files = glob($dir . '/backup_sipasbangda_*.sql');
    if (!$files) {
        return [];
    }

    $list = [];
    foreach ($files as $f) {
        $filename = basename($f);
        $size = filesize($f);
        $mtime = filemtime($f);
        $list[] = [
            'filename'   => $filename,
            'path'       => $f,
            'size_bytes' => $size,
            'size_human' => format_bytes($size),
            'mtime'      => $mtime,
            'date'       => date('d-m-Y H:i:s', $mtime),
            'sha256'     => hash_file('sha256', $f),
        ];
    }

    // Urutkan dari yang terbaru
    usort($list, fn($a, $b) => $b['mtime'] <=> $a['mtime']);
    return $list;
}

/**
 * Menghapus berkas cadangan database tertentu dengan validasi traversal.
 */
function delete_backup_file(string $filename): bool {
    $clean = basename($filename);
    if (!str_starts_with($clean, 'backup_sipasbangda_') || !str_ends_with($clean, '.sql')) {
        throw new RuntimeException('Nama berkas cadangan tidak valid.');
    }
    $dir = get_backup_dir();
    $path = $dir . '/' . $clean;
    if (is_file($path)) {
        return unlink($path);
    }
    return false;
}

/**
 * Menghapus cadangan lama yang melebihi batas retensi (misal 30 hari).
 */
function clean_old_backups(int $retentionDays = 30): int {
    $dir = get_backup_dir();
    $files = glob($dir . '/backup_sipasbangda_*.sql');
    if (!$files) return 0;

    $threshold = time() - ($retentionDays * 86400);
    $deleted = 0;
    foreach ($files as $f) {
        if (filemtime($f) < $threshold) {
            if (unlink($f)) {
                $deleted++;
            }
        }
    }
    return $deleted;
}

function format_bytes(int $bytes): string {
    if ($bytes >= 1073741824) {
        return number_format($bytes / 1073741824, 2) . ' GB';
    }
    if ($bytes >= 1048576) {
        return number_format($bytes / 1048576, 2) . ' MB';
    }
    if ($bytes >= 1024) {
        return number_format($bytes / 1024, 2) . ' KB';
    }
    return $bytes . ' B';
}

