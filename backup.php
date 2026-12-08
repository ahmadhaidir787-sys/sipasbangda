<?php
declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/backup_service.php';
require_super_admin();

$title = 'Cadangan & Pemulihan Database';
$active = 'backup';
$notice = flash_message('ok');
$error = '';

$backupDir = get_backup_dir();

// Handle aksi POST
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    try {
        // =====================================================================
        // 1. BUAT CADANGAN BARU INSTAN
        // =====================================================================
        if ($action === 'create_backup') {
            $note = trim($_POST['note'] ?? '');
            $res = create_database_backup($pdo, $note ?: 'Pencadangan manual oleh Super Admin');
            redirect_with('backup.php', 'ok', sprintf(
                'Cadangan database berhasil dibuat: %s (%s, %d tabel, %d baris).',
                $res['filename'],
                $res['size_human'],
                $res['tables_count'],
                $res['rows_count']
            ));
        }

        // =====================================================================
        // 2. PULIHKAN DARI BERKAS CADANGAN YANG ADA DI SERVER
        // =====================================================================
        elseif ($action === 'restore_server') {
            $filename = basename(trim($_POST['filename'] ?? ''));
            $filePath = $backupDir . '/' . $filename;
            if (!is_file($filePath)) {
                throw new RuntimeException('Berkas cadangan tidak ditemukan di server.');
            }

            $res = restore_database_backup($pdo, $filePath);
            redirect_with('backup.php', 'ok', sprintf(
                'Pemulihan database berhasil dari %s (%d query dieksekusi dalam %s detik).',
                $res['filename'],
                $res['queries_count'],
                $res['duration']
            ));
        }

        // =====================================================================
        // 3. UNGGAH & PULIHKAN DARI BERKAS KOMPUTER LOKAL
        // =====================================================================
        elseif ($action === 'upload_restore') {
            $file = $_FILES['sql_file'] ?? null;
            if (!$file || !isset($file['error']) || $file['error'] !== UPLOAD_ERR_OK) {
                throw new RuntimeException('Unggah berkas gagal. Periksa kembali berkas SQL Anda.');
            }

            $original = (string)$file['name'];
            if (strtolower(pathinfo($original, PATHINFO_EXTENSION)) !== 'sql') {
                throw new RuntimeException('Format berkas tidak valid. Hanya berkas .sql yang diizinkan.');
            }

            $tmpPath = $file['tmp_name'];
            $res = restore_database_backup($pdo, $tmpPath);
            redirect_with('backup.php', 'ok', sprintf(
                'Pemulihan database dari berkas unggahan "%s" berhasil (%d query dieksekusi dalam %s detik).',
                $original,
                $res['queries_count'],
                $res['duration']
            ));
        }

        // =====================================================================
        // 4. HAPUS BERKAS CADANGAN
        // =====================================================================
        elseif ($action === 'delete_backup') {
            $filename = basename(trim($_POST['filename'] ?? ''));
            if (delete_backup_file($filename)) {
                audit_log($pdo, 'DELETE_BACKUP', 'system_backup', null, ['filename' => $filename]);
                redirect_with('backup.php', 'ok', 'Berkas cadangan "' . $filename . '" berhasil dihapus.');
            } else {
                throw new RuntimeException('Gagal menghapus berkas cadangan.');
            }
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

// Handle pengunduhan file cadangan (GET action=download)
if (isset($_GET['action']) && $_GET['action'] === 'download') {
    $filename = basename(trim($_GET['file'] ?? ''));
    if (!str_starts_with($filename, 'backup_sipasbangda_') || !str_ends_with($filename, '.sql')) {
        http_response_code(400);
        exit('Nama berkas tidak valid.');
    }
    $path = $backupDir . '/' . $filename;
    if (!is_file($path)) {
        http_response_code(404);
        exit('Berkas cadangan tidak ditemukan.');
    }

    audit_log($pdo, 'DOWNLOAD_BACKUP', 'system_backup', null, [
        'filename' => $filename,
        'size'     => filesize($path)
    ]);

    header('Content-Type: application/sql; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . filesize($path));
    header('Cache-Control: private, no-store, max-age=0');
    readfile($path);
    exit;
}

// Ambil daftar file backup yang ada
$backupFiles = get_backup_files();
$totalSize = array_sum(array_column($backupFiles, 'size_bytes'));
$lastBackupDate = !empty($backupFiles) ? $backupFiles[0]['date'] : 'Belum pernah ada cadangan';

require __DIR__ . '/includes/page_top.php';
?>

<div style="display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:12px;margin-bottom:14px">
    <div>
        <h1 style="margin:0 0 4px">Pencadangan & Pemulihan Database</h1>
        <p class="muted" style="margin:0">
            Pengelolaan cadangan database terpusat untuk menjamin kelangsungan data (*Disaster Recovery*) Ditjen Bina Pembangunan Daerah.
        </p>
    </div>
    <form method="post" style="margin:0">
        <input type="hidden" name="csrf_token" value="<?=e(csrf_token())?>">
        <input type="hidden" name="action" value="create_backup">
        <button type="submit" class="btn primary" style="padding:9px 16px;font-size:13px">
            💾 Buat Cadangan Sekarang
        </button>
    </form>
</div>

<?php if ($notice): ?><div class="notice"><?=e($notice)?></div><?php endif; ?>
<?php if ($error): ?><div class="notice err"><?=e($error)?></div><?php endif; ?>

<!-- RINGKASAN STATUS CADANGAN -->
<section class="kpi-grid" style="margin-bottom:20px">
    <article class="kpi">
        <span>Jumlah Berkas Cadangan</span>
        <strong><?=count($backupFiles)?></strong>
        <small>Tersimpan aman di server</small>
    </article>
    <article class="kpi">
        <span>Total Ruang Penyimpanan</span>
        <strong><?=format_bytes((int)$totalSize)?></strong>
        <small>Folder storage/backups/</small>
    </article>
    <article class="kpi" style="border-left:4px solid #16845b">
        <span>Waktu Cadangan Terakhir</span>
        <strong style="font-size:18px;margin-top:16px;color:#102a43"><?=e($lastBackupDate)?></strong>
        <small>Status integritas termonitor</small>
    </article>
    <article class="kpi" style="border-left:4px solid #1769aa">
        <span>Kebijakan Retensi Otomatis</span>
        <strong style="font-size:18px;margin-top:16px;color:#1769aa">30 Hari</strong>
        <small>Rotasi pembersihan berkas lama</small>
    </article>
</section>

<!-- DAFTAR BERKAS CADANGAN DI SERVER -->
<section class="panel pad" style="margin-bottom:24px">
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:14px;flex-wrap:wrap;gap:8px">
        <div>
            <h2 style="margin:0 0 3px;font-size:16px">Daftar Berkas Cadangan Database (.sql)</h2>
            <small class="muted">Seluruh berkas terenkripsi dan disimpan di luar akses langsung peramban.</small>
        </div>
    </div>

    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>Nama Berkas Cadangan</th>
                    <th>Waktu Dibuat</th>
                    <th>Ukuran</th>
                    <th>Checksum SHA-256</th>
                    <th>Aksi Pengelolaan</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($backupFiles)): ?>
                    <tr>
                        <td colspan="5" class="empty">
                            Belum ada berkas cadangan database. Klik tombol <b>"Buat Cadangan Sekarang"</b> di atas.
                        </td>
                    </tr>
                <?php else: foreach ($backupFiles as $bf): ?>
                    <tr>
                        <td>
                            <b><?=e($bf['filename'])?></b>
                        </td>
                        <td><?=e($bf['date'])?> WIB</td>
                        <td><b><?=e($bf['size_human'])?></b></td>
                        <td>
                            <code style="font-size:11px;color:#596d82" title="<?=e($bf['sha256'])?>">
                                <?=substr($bf['sha256'], 0, 16)?>...
                            </code>
                        </td>
                        <td>
                            <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
                                <!-- Tombol Unduh -->
                                <a href="backup.php?action=download&file=<?=urlencode($bf['filename'])?>" class="btn small" style="background:#eaf3fb;color:#1768a8;border:1px solid #c7dff3;font-size:12px;padding:5px 8px;text-decoration:none">
                                    📥 Unduh
                                </a>

                                <!-- Tombol Pulihkan (Restore) -->
                                <form method="post" style="display:inline;margin:0" onsubmit="return confirm('PERINGATAN KRITIS:\nApakah Anda yakin ingin MEMULIHKAN database dari berkas \'<?=e(addslashes($bf['filename']))?>\'?\n\nSeluruh data database saat ini akan ditimpa dengan data cadangan ini!');">
                                    <input type="hidden" name="csrf_token" value="<?=e(csrf_token())?>">
                                    <input type="hidden" name="action" value="restore_server">
                                    <input type="hidden" name="filename" value="<?=e($bf['filename'])?>">
                                    <button type="submit" class="btn small" style="background:#fff4df;color:#a96908;border:1px solid #fae1ba;font-size:12px;padding:5px 8px">
                                        🔄 Pulihkan
                                    </button>
                                </form>

                                <!-- Tombol Hapus -->
                                <form method="post" style="display:inline;margin:0" onsubmit="return confirm('Apakah Anda yakin ingin menghapus berkas cadangan \'<?=e(addslashes($bf['filename']))?>\'?');">
                                    <input type="hidden" name="csrf_token" value="<?=e(csrf_token())?>">
                                    <input type="hidden" name="action" value="delete_backup">
                                    <input type="hidden" name="filename" value="<?=e($bf['filename'])?>">
                                    <button type="submit" class="btn small" style="background:#ffeded;color:#bb3b3b;border:1px solid #f8d7d7;font-size:12px;padding:5px 8px">
                                        🗑 Hapus
                                    </button>
                                </form>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</section>

<!-- PANEL UNGGAH & PULIHKAN DARI BERKAS LUAR -->
<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:20px;margin-bottom:24px">
    <section class="panel pad" style="margin:0">
        <h3 style="margin:0 0 6px;font-size:15px;color:#102a43">Unggah & Pulihkan Berkas Cadangan (.sql)</h3>
        <p class="muted" style="font-size:12px;margin:0 0 14px">
            Gunakan fitur ini jika Anda memindahkan database dari server lain atau memulihkan dari arsip penyimpanan fisik terpisah.
        </p>

        <form method="post" enctype="multipart/form-data" onsubmit="return confirm('PERINGATAN:\nMemulihkan database dari berkas luar akan menimpa seluruh tabel yang ada saat ini. Lanjutkan proses pemulihan?');">
            <input type="hidden" name="csrf_token" value="<?=e(csrf_token())?>">
            <input type="hidden" name="action" value="upload_restore">

            <label style="display:grid;gap:6px;font-size:13px;font-weight:600">
                Pilih Berkas SQL Cadangan *
                <input type="file" name="sql_file" accept=".sql" required style="padding:8px">
            </label>

            <p style="margin-top:14px">
                <button type="submit" class="btn" style="background:#d97706;color:#fff;padding:9px 16px;font-size:13px">
                    🚀 Unggah & Pulihkan Sekarang
                </button>
            </p>
        </form>
    </section>

    <!-- PANDUAN OTOMATISASI PENJADWALAN (TASK SCHEDULER / CRON) -->
    <section class="panel pad" style="margin:0;background:#f9fbfd">
        <h3 style="margin:0 0 6px;font-size:15px;color:#102a43">Penjadwalan Cadangan Otomatis Berkala</h3>
        <p class="muted" style="font-size:12px;margin:0 0 10px;line-height:1.6">
            Pencadangan database dapat dijalankan otomatis setiap hari melalui Windows Task Scheduler atau crontab Linux:
        </p>

        <div style="font-size:12px;font-weight:700;color:#102a43;margin-bottom:4px">Perintah CLI (Windows Task Scheduler / Cmd):</div>
        <code style="display:block;background:#eef3f8;padding:8px 12px;border-radius:6px;font-size:11px;color:#173f5f;word-break:break-all;margin-bottom:12px">
            C:\xampp\php\php.exe C:\xampp\htdocs\sipasbangda\cron_backup.php
        </code>

        <div style="font-size:12px;font-weight:700;color:#102a43;margin-bottom:4px">Linux Crontab (Setiap Hari Pukul 23:00 WIB):</div>
        <code style="display:block;background:#eef3f8;padding:8px 12px;border-radius:6px;font-size:11px;color:#173f5f;word-break:break-all">
            0 23 * * * php /var/www/html/sipasbangda/cron_backup.php > /dev/null 2>&1
        </code>
    </section>
</div>

<?php require __DIR__ . '/includes/page_bottom.php'; ?>

