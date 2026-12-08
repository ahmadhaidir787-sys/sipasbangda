<?php
declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';
require_login();
require_role_any(['SUPER_ADMIN', 'ADMIN_PERSURATAN']);

$title = 'Edit Surat Eksternal';
$active = 'surat_masuk';
$active_sub = 'daftar';
$notice = flash_message('ok');
$error = '';

$canManage = has_any_role(['SUPER_ADMIN', 'ADMIN_PERSURATAN']);
if (!$canManage) {
    http_response_code(403);
    exit('Akses ditolak. Hanya Administrator dan Petugas Persuratan yang berwenang mengubah surat.');
}

// Pastikan kolom pimpinan pemberi arahan & nomor agenda Sesditjen tersedia (idempoten)
try {
    $smColsNow = $pdo->query("SHOW COLUMNS FROM surat_masuk")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('pimpinan_pemberi_arahan', $smColsNow, true)) {
        $pdo->exec("ALTER TABLE surat_masuk ADD COLUMN pimpinan_pemberi_arahan VARCHAR(30) NULL AFTER sifat_surat");
    }
    if (!in_array('nomor_agenda_sesditjen', $smColsNow, true)) {
        $pdo->exec("ALTER TABLE surat_masuk ADD COLUMN nomor_agenda_sesditjen VARCHAR(60) NULL AFTER pimpinan_pemberi_arahan");
    }
} catch (Throwable $e) {
    $error = 'Gagal menyiapkan kolom pimpinan pemberi arahan: ' . $e->getMessage();
}

$smId = (int)($_GET['id'] ?? 0);
if ($smId <= 0) {
    header('Location: surat_masuk.php');
    exit;
}

$st = $pdo->prepare("
    SELECT sm.*, 
        (SELECT f.id FROM surat_masuk_files f WHERE f.surat_masuk_id = sm.id ORDER BY f.id DESC LIMIT 1) AS file_id,
        (SELECT f.original_name FROM surat_masuk_files f WHERE f.surat_masuk_id = sm.id ORDER BY f.id DESC LIMIT 1) AS file_name
    FROM surat_masuk sm 
    WHERE sm.id = ?
");
$st->execute([$smId]);
$surat = $st->fetch();

if (!$surat) {
    redirect_with('surat_masuk.php', 'err', 'Surat eksternal tidak ditemukan.');
}

// PROSES UPDATE
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $suratDari      = trim($_POST['surat_dari'] ?? '');
    $nomorSurat     = trim($_POST['nomor_surat'] ?? '');
    $tanggalSurat   = $_POST['tanggal_surat'] ?? '';
    $tanggalTerima  = $_POST['tanggal_terima'] ?? '';
    $perihal        = trim($_POST['perihal'] ?? '');
    $arahanMenteri  = trim($_POST['arahan_menteri'] ?? '');
    $arahanSekjen   = trim($_POST['arahan_sekjen_wamen'] ?? '');
    $sifatSurat     = $_POST['sifat_surat'] ?? 'BIASA';
    $pimpinan       = $_POST['pimpinan_pemberi_arahan'] ?? '';
    if (!in_array($pimpinan, ['DIRJEN', 'SESDITJEN', 'KASUBBAG_TUPIM'], true)) $pimpinan = '';

    if ($suratDari === '' || $nomorSurat === '' || !$tanggalSurat || !$tanggalTerima || $perihal === '') {
        $error = 'Field Surat Dari, Nomor Surat, Tanggal Surat, Tanggal Diterima, dan Perihal wajib diisi.';
    } else {
        $uploadedFile = $_FILES['dokumen_surat'] ?? null;
        $hasFile = ($uploadedFile && $uploadedFile['error'] === UPLOAD_ERR_OK && $uploadedFile['size'] > 0);
        $allowedExts = ['pdf', 'doc', 'docx', 'jpg', 'jpeg', 'png'];

        if ($hasFile) {
            $ext = strtolower(pathinfo($uploadedFile['name'], PATHINFO_EXTENSION));
            if (!in_array($ext, $allowedExts, true)) {
                $error = 'Format file tidak didukung. Harap unggah berkas PDF atau dokumen.';
            } elseif ($uploadedFile['size'] > 25 * 1024 * 1024) {
                $error = 'Ukuran berkas melebihi 25 MB.';
            }
        }

        if (!$error) {
            try {
                $pdo->beginTransaction();

                $stUp = $pdo->prepare("
                    UPDATE surat_masuk SET
                        asal_nama = ?,
                        nomor_surat = ?,
                        tanggal_surat = ?,
                        tanggal_terima = ?,
                        perihal = ?,
                        arahan_menteri = ?,
                        arahan_sekjen_wamen = ?,
                        sifat_surat = ?,
                        pimpinan_pemberi_arahan = ?
                    WHERE id = ?
                ");
                $stUp->execute([
                    $suratDari,
                    $nomorSurat,
                    $tanggalSurat,
                    $tanggalTerima . ' ' . date('H:i:s'),
                    $perihal,
                    $arahanMenteri ?: null,
                    $arahanSekjen ?: null,
                    $sifatSurat,
                    $pimpinan ?: null,
                    $smId
                ]);

                // Nomor agenda Sesditjen dibuat otomatis, hanya bila surat belum punya.
                // Nomor yang sudah terbentuk tidak diubah atau dihapus meski pimpinan diganti.
                if ($pimpinan === 'SESDITJEN') {
                    ensure_agenda_sesditjen($pdo, $smId);
                }

                if ($hasFile) {
                    $ext = strtolower(pathinfo($uploadedFile['name'], PATHINFO_EXTENSION));
                    $fileNameOnDisk = sprintf('sm_%d_%s_%s.%s', $smId, date('Ymd_His'), bin2hex(random_bytes(4)), $ext);
                    $targetDir = __DIR__ . '/storage/uploads/surat_masuk';
                    if (!is_dir($targetDir)) mkdir($targetDir, 0755, true);

                    $targetPath = $targetDir . '/' . $fileNameOnDisk;
                    $storageRelative = 'storage/uploads/surat_masuk/' . $fileNameOnDisk;

                    if (move_uploaded_file($uploadedFile['tmp_name'], $targetPath)) {
                        $fileSha = hash_file('sha256', $targetPath) ?: null;
                        $mime = mime_content_type($targetPath) ?: 'application/pdf';
                        $fileSize = filesize($targetPath);

                        $stFile = $pdo->prepare("
                            INSERT INTO surat_masuk_files (
                                surat_masuk_id, kategori_file, original_name,
                                storage_path, mime_type, size_bytes, sha256,
                                version_no, uploaded_by
                            ) VALUES (?, 'SURAT_ASLI', ?, ?, ?, ?, ?, 1, ?)
                        ");
                        $stFile->execute([
                            $smId,
                            $uploadedFile['name'],
                            $storageRelative,
                            $mime,
                            $fileSize,
                            $fileSha,
                            $_SESSION['user']['id']
                        ]);
                    }
                }

                audit_log($pdo, 'UPDATE', 'surat_masuk', $smId, [
                    'nomor_agenda' => $surat['nomor_agenda'],
                    'nomor_surat' => $nomorSurat,
                    'asal' => $suratDari
                ]);

                $pdo->commit();
                redirect_with('surat_masuk.php', 'ok', 'Data surat eksternal (' . $surat['nomor_agenda'] . ') berhasil diperbarui.');
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $error = 'Gagal memperbarui surat eksternal: ' . $e->getMessage();
            }
        }
    }
}

require __DIR__ . '/includes/page_top.php';
?>

<div style="display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:12px;margin-bottom:14px">
    <div>
        <h1 style="margin:0 0 4px;font-size:22px">Edit Surat Eksternal: <?=e($surat['nomor_agenda'])?></h1>
        <p style="margin:0;color:#64748b;font-size:13px">
            Perbaiki data registrasi atau unggah ulang naskah surat fisik yang telah dipindai.
        </p>
    </div>
    <div>
        <a href="surat_masuk.php" class="btn" style="background:#fff;border:1px solid #cbd5e1;color:#334155">
            ← Kembali ke Daftar Surat Eksternal
        </a>
    </div>
</div>

<?php if ($notice): ?><div class="notice"><?=e($notice)?></div><?php endif; ?>
<?php if ($error): ?><div class="notice err"><?=e($error)?></div><?php endif; ?>

<section class="panel pad">
    <form method="post" enctype="multipart/form-data">
        <input type="hidden" name="csrf_token" value="<?=e(csrf_token())?>">

        <div class="form-grid">
            <!-- NOMOR AGENDA (READONLY / OTOMATIS) -->
            <label>Nomor Agenda (Dibuat otomatis oleh sistem)
                <input value="<?=e($surat['nomor_agenda'])?>" disabled style="background:#f1f5f9;font-family:monospace;font-weight:700;color:#1e40af">
            </label>

            <!-- SIFAT SURAT -->
            <label>Sifat Surat
                <select name="sifat_surat">
                    <option value="BIASA" <?=$surat['sifat_surat']==='BIASA'?'selected':''?>>Biasa</option>
                    <option value="PENTING" <?=$surat['sifat_surat']==='PENTING'?'selected':''?>>Penting</option>
                    <option value="RAHASIA" <?=$surat['sifat_surat']==='RAHASIA'?'selected':''?>>Rahasia</option>
                    <option value="SANGAT_RAHASIA" <?=$surat['sifat_surat']==='SANGAT_RAHASIA'?'selected':''?>>Sangat Rahasia</option>
                </select>
            </label>


            <!-- PIMPINAN PEMBERI ARAHAN -->
            <label>Pimpinan Pemberi Arahan
                <select name="pimpinan_pemberi_arahan" id="pimpinanPemberi">
                    <option value="" <?=($surat['pimpinan_pemberi_arahan'] ?? '')==='' ? 'selected' : ''?>>— Belum ditentukan —</option>
                    <option value="DIRJEN" <?=($surat['pimpinan_pemberi_arahan'] ?? '')==='DIRJEN' ? 'selected' : ''?>>Direktur Jenderal (Dirjen)</option>
                    <option value="SESDITJEN" <?=($surat['pimpinan_pemberi_arahan'] ?? '')==='SESDITJEN' ? 'selected' : ''?>>Sekretaris Ditjen (Sesditjen)</option>
                    <option value="KASUBBAG_TUPIM" <?=($surat['pimpinan_pemberi_arahan'] ?? '')==='KASUBBAG_TUPIM' ? 'selected' : ''?>>Kasubbag Tata Usaha Pimpinan</option>
                </select>
            </label>

            <label>Nomor Agenda Sesditjen (Otomatis)
                <input value="<?=e(($surat['nomor_agenda_sesditjen'] ?? '') !== '' ? $surat['nomor_agenda_sesditjen'] : 'Dibuat otomatis bila pimpinan = Sesditjen')?>" disabled style="background:#f1f5f9;font-family:monospace;font-weight:700;color:#1e40af">
            </label>


            <!-- SURAT DARI -->
            <label>Surat Dari (Instansi / Pengirim) *
                <input name="surat_dari" required maxlength="200" value="<?=e($surat['asal_nama'])?>">
            </label>

            <!-- NOMOR SURAT -->
            <label>Nomor Surat (Nomor pada Surat Asli) *
                <input name="nomor_surat" required maxlength="180" value="<?=e($surat['nomor_surat'])?>">
            </label>

            <!-- TANGGAL SURAT -->
            <label>Tanggal Surat *
                <input type="date" name="tanggal_surat" required value="<?=e(date('Y-m-d', strtotime($surat['tanggal_surat'])))?>">
            </label>

            <!-- TANGGAL DITERIMA -->
            <label>Tanggal Diterima di ULA *
                <input type="date" name="tanggal_terima" required value="<?=e(date('Y-m-d', strtotime($surat['tanggal_terima'])))?>">
            </label>

            <!-- PERIHAL -->
            <label class="wide">Perihal Surat *
                <textarea name="perihal" rows="2" required><?=e($surat['perihal'])?></textarea>
            </label>

            <!-- ARAHAN MENTERI -->
            <label class="wide" style="background:#fefce8;border:1px solid #fde047;padding:14px;border-radius:8px">
                <b style="color:#854d0e;display:block;margin-bottom:4px">🏛️ Arahan Menteri</b>
                <textarea name="arahan_menteri" rows="2"><?=e($surat['arahan_menteri'] ?? '')?></textarea>
            </label>

            <!-- ARAHAN SEKJEN / WAMEN -->
            <label class="wide" style="background:#f0fdf4;border:1px solid #bbf7d0;padding:14px;border-radius:8px">
                <b style="color:#166534;display:block;margin-bottom:4px">🏛️ Arahan Sekjen / Wamen</b>
                <textarea name="arahan_sekjen_wamen" rows="2"><?=e($surat['arahan_sekjen_wamen'] ?? '')?></textarea>
            </label>

            <!-- UPLOAD BERKAS BARU / PRATINJAU -->
            <label class="wide" style="background:#f8fafc;border:1px dashed #cbd5e1;padding:16px;border-radius:8px">
                <b style="color:#1e293b;display:block;margin-bottom:4px">📎 Berkas Hasil Pemindaian Surat (PDF)</b>
                <?php if ($surat['file_id']): ?>
                    <div style="margin-bottom:8px;font-size:12px;color:#0284c7">
                        Berkas saat ini: <b><?=e($surat['file_name'])?></b> 
                        (<a href="file_download.php?type=SURAT_MASUK&id=<?=$surat['file_id']?>" target="_blank">Unduh / Buka File</a>)
                    </div>
                <?php endif; ?>
                <input type="file" name="dokumen_surat" accept=".pdf,.doc,.docx,.jpg,.jpeg,.png">
                <div class="field-hint">Pilih file baru hanya jika ingin mengganti berkas yang sudah ada.</div>
            </label>
        </div>

        <div style="margin-top:20px;display:flex;gap:10px;align-items:center;padding-top:16px;border-top:1px solid #e2e8f0">
            <button type="submit" class="btn primary" style="padding:10px 22px">
                Simpan Perubahan
            </button>
            <a href="surat_masuk.php" class="btn" style="background:#f1f5f9;border:1px solid #cbd5e1;color:#475569">
                Batal
            </a>
        </div>
    </form>
</section>



<?php require __DIR__ . '/includes/page_bottom.php'; ?>

