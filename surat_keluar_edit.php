<?php
declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';
require_login();

$title = 'Edit Surat Internal';
$active = 'surat_keluar';
$active_sub = 'daftar';
$notice = flash_message('ok');
$error = '';

$canManage = has_any_role(['SUPER_ADMIN', 'ADMIN_PERSURATAN', 'OPERATOR_UNIT']);
$isOperatorUnit = is_operator_unit();
if (!$canManage) {
    http_response_code(403);
    exit('Akses ditolak. Hanya Administrator, Petugas Persuratan, dan Operator Unit yang berwenang mengubah surat internal.');
}

$skId = (int)($_GET['id'] ?? 0);
if ($skId <= 0) {
    header('Location: surat_keluar.php');
    exit;
}

$st = $pdo->prepare("
    SELECT sk.*, up.unit_name AS nama_unit_pengolah, up.unit_code AS kode_unit_pengolah,
        (SELECT f.id FROM surat_keluar_files f WHERE f.surat_keluar_id = sk.id ORDER BY f.id DESC LIMIT 1) AS file_id,
        (SELECT f.original_name FROM surat_keluar_files f WHERE f.surat_keluar_id = sk.id ORDER BY f.id DESC LIMIT 1) AS file_name
    FROM surat_keluar sk
    LEFT JOIN units up ON up.id = sk.unit_pengolah_id
    WHERE sk.id = ?
");
$st->execute([$skId]);
$surat = $st->fetch();

if (!$surat) {
    redirect_with('surat_keluar.php', 'err', 'Surat internal tidak ditemukan.');
}
if ($isOperatorUnit && (int)$surat['unit_pengolah_id'] !== user_unit_id()) {
    http_response_code(403);
    exit('Akses ditolak. Anda hanya berwenang mengubah surat internal milik unit Anda sendiri.');
}

// PROSES UPDATE
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $unitPengolahId = $isOperatorUnit ? user_unit_id() : (int)($_POST['unit_pengolah_id'] ?? 0);
    $nomorNotaDinas = trim($_POST['nomor_nota_dinas'] ?? '');
    $tanggalNd      = $_POST['tanggal_nota_dinas'] ?? '';
    $tujuanNama     = trim($_POST['tujuan_nama'] ?? '');
    $perihal        = trim($_POST['perihal'] ?? '');
    $status         = $isOperatorUnit ? (string)$surat['status'] : ($_POST['status'] ?? '');
    if (!in_array($status, sk_status_options($surat['status']), true)) $status = (string)$surat['status'];
    $nomorResmi     = trim($_POST['nomor_surat'] ?? '');
    $tanggalResmi   = $_POST['tanggal_surat'] ?? '';
    $catatanEdit    = trim($_POST['catatan_perubahan'] ?? '');

    $stU = $pdo->prepare("SELECT id, unit_code, unit_name FROM units WHERE id = ? AND level_unit IN ('ESELON_I', 'ESELON_II') AND is_active = 1");
    $stU->execute([$unitPengolahId]);
    $unitPengolah = $stU->fetch();

    if (!$unitPengolah) {
        $error = 'Pilih Direktorat Eselon II yang sah.';
    } elseif ($nomorNotaDinas === '' || !$tanggalNd || $perihal === '') {
        $error = 'Nomor Nota Dinas, Tanggal Nota Dinas, dan Perihal wajib diisi.';
    } else {
        $uploadedFile = $_FILES['dokumen_nd'] ?? null;
        $hasFile = ($uploadedFile && $uploadedFile['error'] === UPLOAD_ERR_OK && $uploadedFile['size'] > 0);
        $allowedExts = ['pdf', 'doc', 'docx', 'jpg', 'jpeg', 'png'];

        if ($hasFile) {
            $ext = strtolower(pathinfo($uploadedFile['name'], PATHINFO_EXTENSION));
            if (!in_array($ext, $allowedExts, true)) {
                $error = 'Format berkas tidak didukung. Harap unggah PDF, DOC, DOCX, atau Gambar.';
            } elseif ($uploadedFile['size'] > 25 * 1024 * 1024) {
                $error = 'Ukuran berkas melebihi batas 25 MB.';
            }
        }

        if (!$error) {
            try {
                $pdo->beginTransaction();

                $stUp = $pdo->prepare("
                    UPDATE surat_keluar SET
                        unit_pengolah_id = ?,
                        nomor_nota_dinas = ?,
                        tanggal_nota_dinas = ?,
                        tujuan_nama = ?,
                        perihal = ?,
                        status = ?,
                        nomor_surat = ?,
                        tanggal_surat = ?
                    WHERE id = ?
                ");
                $stUp->execute([
                    $unitPengolah['id'],
                    $nomorNotaDinas,
                    $tanggalNd,
                    $tujuanNama ?: 'Sesuai Nota Dinas',
                    $perihal,
                    $status,
                    $nomorResmi ?: null,
                    $tanggalResmi ?: null,
                    $skId
                ]);

                // Catat perubahan status naskah pada riwayat status
                if ($status !== (string)$surat['status']) {
                    $pdo->prepare("INSERT INTO surat_keluar_status_histories (surat_keluar_id, status_lama, status_baru, keterangan, changed_by) VALUES (?, ?, ?, ?, ?)")
                        ->execute([$skId, $surat['status'], $status, 'Status diubah melalui Edit Surat Internal', $_SESSION['user']['id']]);
                }

                // Simpan catatan riwayat perubahan
                $logNote = 'Perubahan data surat internal dilakukan oleh petugas.';
                if ($catatanEdit !== '') {
                    $logNote .= "\nCatatan Perubahan: " . $catatanEdit;
                }
                $stKh = $pdo->prepare("INSERT INTO surat_keluar_keterangan_histories (surat_keluar_id, keterangan, created_by, created_at) VALUES (?, ?, ?, NOW())");
                $stKh->execute([$skId, $logNote, $_SESSION['user']['id']]);

                if ($hasFile) {
                    $ext = strtolower(pathinfo($uploadedFile['name'], PATHINFO_EXTENSION));
                    $fileNameOnDisk = sprintf('sk_%d_%s_%s.%s', $skId, date('Ymd_His'), bin2hex(random_bytes(4)), $ext);
                    $targetDir = __DIR__ . '/storage/uploads/surat_keluar';
                    if (!is_dir($targetDir)) mkdir($targetDir, 0755, true);

                    $targetPath = $targetDir . '/' . $fileNameOnDisk;
                    $storageRelative = 'storage/uploads/surat_keluar/' . $fileNameOnDisk;

                    if (move_uploaded_file($uploadedFile['tmp_name'], $targetPath)) {
                        $stFile = $pdo->prepare("
                            INSERT INTO surat_keluar_files (
                                surat_keluar_id, kategori_file, original_name,
                                storage_path, mime_type, size_bytes, sha256,
                                version_no, uploaded_by
                            ) VALUES (?, 'NOTA_DINAS', ?, ?, ?, ?, ?, 1, ?)
                        ");
                        $stFile->execute([
                            $skId,
                            $uploadedFile['name'],
                            $storageRelative,
                            mime_content_type($targetPath) ?: 'application/pdf',
                            filesize($targetPath),
                            hash_file('sha256', $targetPath) ?: null,
                            $_SESSION['user']['id']
                        ]);
                    }
                }

                audit_log($pdo, 'UPDATE', 'surat_keluar', $skId, [
                    'nomor_agenda' => $surat['nomor_agenda'],
                    'nomor_nota_dinas' => $nomorNotaDinas
                ]);

                // Status naskah DISPOSISI -> nomor disposisi dibuat otomatis (bila belum ada)
                $noDisp = ensure_nomor_disposisi_sk($pdo, $skId);

                $pdo->commit();
                redirect_with('surat_keluar.php', 'ok', 'Data surat internal (' . $surat['nomor_agenda'] . ') berhasil diperbarui.' . ($noDisp ? ' No. Disposisi: ' . $noDisp : ''));
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $error = 'Gagal memperbarui surat internal: ' . $e->getMessage();
            }
        }
    }
}

$masterDirektorat = $pdo->query("
    SELECT id, unit_code, unit_name, level_unit 
    FROM units 
    WHERE level_unit IN ('ESELON_I', 'ESELON_II') AND is_active = 1 
    ORDER BY FIELD(unit_code, 'DITJEN_BANGDA', 'SETDIT', 'DIT_PEIPD', 'DIT_SUPD1', 'DIT_SUPD2', 'DIT_SUPD3', 'DIT_SUPD4', 'DIT_FKKPD'), unit_name ASC
")->fetchAll();

require __DIR__ . '/includes/page_top.php';
?>

<div style="display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:12px;margin-bottom:14px">
    <div>
        <h1 style="margin:0 0 4px;font-size:22px">Edit Surat Internal: <?=e($surat['nomor_agenda'])?></h1>
        <p style="margin:0;color:#64748b;font-size:13px">
            Perbarui data Nota Dinas atau naskah surat internal yang telah diregistrasi.
        </p>
    </div>
    <div>
        <a href="surat_keluar.php" class="btn" style="background:#fff;border:1px solid #cbd5e1;color:#334155">
            ← Kembali ke Daftar Surat Internal
        </a>
    </div>
</div>

<?php if ($notice): ?><div class="notice"><?=e($notice)?></div><?php endif; ?>
<?php if ($error): ?><div class="notice err"><?=e($error)?></div><?php endif; ?>

<section class="panel pad">
    <form method="post" enctype="multipart/form-data">
        <input type="hidden" name="csrf_token" value="<?=e(csrf_token())?>">

        <div class="form-grid">
            <label>Nomor Agenda (Terkunci oleh Sistem)
                <input value="<?=e($surat['nomor_agenda'])?>" disabled style="background:#f1f5f9;font-family:monospace;font-weight:700;color:#1e40af">
            </label>

            <label>Surat Dari (Direktorat Eselon II) *
                <?php if ($isOperatorUnit): ?>
                    <input type="hidden" name="unit_pengolah_id" value="<?=user_unit_id()?>">
                    <input value="<?=e(($surat['nama_unit_pengolah'] ?? '-') . ' (' . ($surat['kode_unit_pengolah'] ?? '') . ')')?>" disabled style="background:#f1f5f9">
                <?php else: ?>
                    <select name="unit_pengolah_id" required>
                        <?php foreach ($masterDirektorat as $dir): ?>
                            <option value="<?=$dir['id']?>" <?=$surat['unit_pengolah_id']==$dir['id']?'selected':''?>>
                                <?=e($dir['unit_name'])?> (<?=e($dir['unit_code'])?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                <?php endif; ?>
            </label>

            <label>Nomor Nota Dinas *
                <input name="nomor_nota_dinas" required maxlength="180" value="<?=e($surat['nomor_nota_dinas'] ?? '')?>">
            </label>

            <label>Tanggal Nota Dinas *
                <input type="date" name="tanggal_nota_dinas" required value="<?=e(date('Y-m-d', strtotime($surat['tanggal_nota_dinas'] ?: date('Y-m-d'))))?>">
            </label>

            <label class="wide">Perihal Surat Internal *
                <input name="perihal" required maxlength="500" value="<?=e($surat['perihal'])?>">
            </label>

            <label>Tujuan / Penerima Surat
                <input name="tujuan_nama" value="<?=e($surat['tujuan_nama'] ?? '')?>">
            </label>

            <label>Status Naskah
                <?php if ($isOperatorUnit): ?>
                    <input type="hidden" name="status" value="<?=e($surat['status'])?>">
                    <input value="<?=e(status_text($surat['status']))?>" disabled style="background:#f1f5f9;font-weight:600">
                <?php else: ?>
                    <select name="status">
                        <?php foreach (sk_status_options($surat['status']) as $st): ?>
                            <option value="<?=$st?>" <?=$surat['status']===$st?'selected':''?>><?=e(status_text($st))?></option>
                        <?php endforeach; ?>
                    </select>
                <?php endif; ?>
            </label>

            <label>Nomor Surat Resmi (Jika Sudah Terbit)
                <input name="nomor_surat" value="<?=e($surat['nomor_surat'] ?? '')?>" placeholder="Contoh: 100.2.1/4321/Bangda">
            </label>

            <label>Tanggal Surat Resmi
                <input type="date" name="tanggal_surat" value="<?=$surat['tanggal_surat'] ? e(date('Y-m-d', strtotime($surat['tanggal_surat']))) : ''?>">
            </label>

            <label class="wide">Alasan / Catatan Perubahan (Akan masuk ke Riwayat)
                <textarea name="catatan_perubahan" rows="2" placeholder="Tuliskan catatan perbaikan data yang dilakukan..."></textarea>
            </label>

            <label class="wide" style="background:#f8fafc;border:1px dashed #cbd5e1;padding:16px;border-radius:8px">
                <b style="color:#1e293b;display:block;margin-bottom:4px">📎 Dokumen Nota Dinas / Naskah Surat Terlampir</b>
                <?php if ($surat['file_id']): ?>
                    <div style="margin-bottom:8px;font-size:12px;color:#0284c7">
                        Berkas saat ini: <b><?=e($surat['file_name'])?></b> 
                        (<a href="file_download.php?type=SURAT_KELUAR&id=<?=$surat['file_id']?>" target="_blank">Unduh / Pratinjau Dokumen</a>)
                    </div>
                <?php endif; ?>
                <input type="file" name="dokumen_nd" accept=".pdf,.doc,.docx,.jpg,.jpeg,.png">
                <div class="field-hint">Pilih berkas baru hanya jika ingin mengganti dokumen yang tersimpan.</div>
            </label>
        </div>

        <div style="margin-top:20px;display:flex;gap:10px;align-items:center;padding-top:16px;border-top:1px solid #e2e8f0">
            <button type="submit" class="btn primary" style="padding:10px 22px">
                Simpan Perubahan
            </button>
            <a href="surat_keluar.php" class="btn" style="background:#f1f5f9;border:1px solid #cbd5e1;color:#475569">
                Batal
            </a>
        </div>
    </form>
</section>

<?php require __DIR__ . '/includes/page_bottom.php'; ?>

