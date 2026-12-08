<?php
declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';
require_login();

$title = 'Registrasi Surat Internal';
$active = 'surat_keluar';
$active_sub = 'registrasi';
$notice = flash_message('ok');
$error = '';

$canManage = has_any_role(['SUPER_ADMIN', 'ADMIN_PERSURATAN', 'OPERATOR_UNIT']);
$isOperatorUnit = is_operator_unit();
if (!$canManage) {
    http_response_code(403);
    exit('Akses ditolak. Hanya Administrator, Petugas Persuratan, dan Operator Unit yang berwenang meregistrasi surat internal.');
}

// =============================================================================
// PROSES SIMPAN REGISTRASI SURAT INTERNAL
// =============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $unitPengolahId = $isOperatorUnit ? user_unit_id() : (int)($_POST['unit_pengolah_id'] ?? 0);
    $nomorNotaDinas = trim($_POST['nomor_nota_dinas'] ?? '');
    $tanggalNd      = $_POST['tanggal_nota_dinas'] ?? '';
    $keterangan     = trim($_POST['keterangan'] ?? '');
    $tujuanNama     = trim($_POST['tujuan_nama'] ?? '');
    $perihal        = trim($_POST['perihal'] ?? '');
    $statusAwal     = $isOperatorUnit ? 'DIPERIKSA' : ($_POST['status'] ?? 'DIPERIKSA');
    if (!in_array($statusAwal, sk_status_options(), true)) $statusAwal = 'DIPERIKSA';
    $submitAction   = $_POST['submit_action'] ?? 'save'; // 'save' atau 'save_and_new'

    // Ambil data direktorat Eselon II
    $stU = $pdo->prepare("SELECT id, unit_code, unit_name FROM units WHERE id = ? AND level_unit IN ('ESELON_I', 'ESELON_II') AND is_active = 1");
    $stU->execute([$unitPengolahId]);
    $unitPengolah = $stU->fetch();

    if (!$unitPengolah) {
        $error = 'Pilih Direktorat Eselon II pengirim (Surat Dari) yang sah.';
    } elseif ($nomorNotaDinas === '' || !$tanggalNd) {
        $error = 'Nomor Nota Dinas dan Tanggal Nota Dinas wajib diisi.';
    } elseif ($perihal === '') {
        $error = 'Perihal surat internal wajib diisi.';
    } else {
        // Validasi unggahan berkas dokumen Nota Dinas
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

                // Format nomor agenda otomatis terpisah per direktorat dan tahun: 0001/KODE/YYYY
                [$agenda, $year, $seq] = generate_agenda_sk($pdo, $unitPengolah['unit_code']);

                $st = $pdo->prepare("
                    INSERT INTO surat_keluar (
                        nomor_agenda, tahun_agenda, urutan_agenda,
                        unit_pengolah_id, nomor_nota_dinas, tanggal_nota_dinas,
                        tujuan_nama, perihal, keterangan,
                        status, created_by
                    ) VALUES (
                        ?, ?, ?,
                        ?, ?, ?,
                        ?, ?, ?,
                        ?, ?
                    )
                ");
                $st->execute([
                    $agenda, $year, $seq,
                    $unitPengolah['id'], $nomorNotaDinas, $tanggalNd,
                    $tujuanNama ?: 'Sesuai Nota Dinas', $perihal, $keterangan ?: null,
                    $statusAwal, $_SESSION['user']['id']
                ]);
                $skId = (int)$pdo->lastInsertId();

                // CATAT RIWAYAT KETERANGAN PERTAMA (Catatan perkembangan tidak boleh hilang)
                $firstNote = 'Registrasi surat internal dari ' . $unitPengolah['unit_name'] . ' (Nomor ND: ' . $nomorNotaDinas . ') telah diterima dan diregistrasi oleh petugas.';
                if ($keterangan !== '') {
                    $firstNote .= "\nCatatan Awal: " . $keterangan;
                }

                $stKh = $pdo->prepare("
                    INSERT INTO surat_keluar_keterangan_histories (
                        surat_keluar_id, keterangan, created_by, created_at
                    ) VALUES (?, ?, ?, NOW())
                ");
                $stKh->execute([$skId, $firstNote, $_SESSION['user']['id']]);

                // Simpan berkas dokumen naskah/Nota Dinas jika ada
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

                // Catat status history
                $h = $pdo->prepare("INSERT INTO surat_keluar_status_histories (surat_keluar_id, status_lama, status_baru, keterangan, changed_by) VALUES (?, NULL, ?, ?, ?)");
                $h->execute([$skId, $statusAwal, 'Registrasi awal Nota Dinas dari ' . $unitPengolah['unit_code'], $_SESSION['user']['id']]);

                audit_log($pdo, 'CREATE', 'surat_keluar', $skId, [
                    'nomor_agenda' => $agenda,
                    'unit' => $unitPengolah['unit_code'],
                    'nomor_nota_dinas' => $nomorNotaDinas
                ]);

                // Status naskah DISPOSISI -> nomor disposisi dibuat otomatis
                $noDisp = ensure_nomor_disposisi_sk($pdo, $skId);
                $infoDisp = $noDisp ? ' | No. Disposisi: ' . $noDisp : '';

                $pdo->commit();

                if ($submitAction === 'save_and_new') {
                    redirect_with('surat_keluar_registrasi.php', 'ok', 'Surat internal berhasil dicatat dengan Nomor Agenda: ' . $agenda . $infoDisp . '. Silakan input surat berikutnya.');
                } else {
                    redirect_with('surat_keluar.php', 'ok', 'Surat internal berhasil dicatat dengan Nomor Agenda: ' . $agenda . $infoDisp);
                }
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $error = 'Gagal menyimpan surat internal: ' . $e->getMessage();
            }
        }
    }
}

// Master Direktorat Eselon II Ditjen Bina Bangda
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
        <h1 style="margin:0 0 4px;font-size:22px">Registrasi Surat Internal</h1>
        <p style="margin:0;color:#64748b;font-size:13px">
            Pencatatan Nota Dinas dan naskah dinas internal dari Direktorat Eselon II di lingkungan Ditjen Bina Pembangunan Daerah.
        </p>
    </div>
    <div>
        <a href="surat_keluar.php" class="btn" style="background:#fff;border:1px solid #cbd5e1;color:#334155">
            📋 Lihat Daftar Surat Internal
        </a>
    </div>
</div>

<?php if ($notice): ?><div class="notice"><?=e($notice)?></div><?php endif; ?>
<?php if ($error): ?><div class="notice err"><?=e($error)?></div><?php endif; ?>

<!-- FORM REGISTRASI SURAT INTERNAL -->
<section class="panel pad">
    <div style="background:#f0fdf4;border:1px solid #bbf7d0;border-radius:8px;padding:12px 16px;margin-bottom:20px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px">
        <div>
            <b style="color:#166534;font-size:13px">Nomor Agenda Surat Internal:</b>
            <span style="font-family:monospace;font-size:13px;background:#fff;padding:4px 10px;border-radius:5px;border:1px solid #86efac;color:#15803d;font-weight:700;margin-left:8px">
                Otomatis oleh Sistem (Format: 0001/[KODE_DIREKTORAT]/<?=date('Y')?>)
            </span>
        </div>
        <span style="font-size:12px;color:#64748b">
            ℹ️ Nomor agenda dibuat otomatis per direktorat dan berbeda dari nomor Nota Dinas sumber.
        </span>
    </div>

    <form method="post" enctype="multipart/form-data">
        <input type="hidden" name="csrf_token" value="<?=e(csrf_token())?>">

        <div class="form-grid">
            <!-- 1. SURAT DARI (DROPDOWN DIREKTORAT ESELON II) -->
            <label>Surat Dari (Direktorat Eselon II Ditjen Bangda) *
                <?php if ($isOperatorUnit): ?>
                    <input type="hidden" name="unit_pengolah_id" value="<?=user_unit_id()?>">
                    <select disabled style="background:#f1f5f9">
                        <?php foreach ($masterDirektorat as $dir): if ((int)$dir['id'] === user_unit_id()): ?>
                            <option selected><?=e($dir['unit_name'])?> (<?=e($dir['unit_code'])?>)</option>
                        <?php endif; endforeach; ?>
                    </select>
                    <div class="field-hint">Terkunci otomatis sesuai unit kerja akun Anda.</div>
                <?php else: ?>
                    <select name="unit_pengolah_id" required autofocus>
                        <option value="">-- Pilih Direktorat Eselon II Pengirim --</option>
                        <?php foreach ($masterDirektorat as $dir): ?>
                            <option value="<?=$dir['id']?>">
                                <?=e($dir['unit_name'])?> (<?=e($dir['unit_code'])?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <div class="field-hint">Pilihan diambil dari master Direktorat resmi, bukan diketik bebas.</div>
                <?php endif; ?>
            </label>

            <!-- STATUS AWAL -->
            <label>Status Naskah Surat
                <?php if ($isOperatorUnit): ?>
                    <input type="hidden" name="status" value="DIPERIKSA">
                    <input value="Diperiksa" disabled style="background:#f1f5f9;font-weight:600">
                <?php else: ?>
                    <select name="status">
                        <?php foreach (sk_status_options() as $st): ?>
                            <option value="<?=$st?>"><?=e(status_text($st))?></option>
                        <?php endforeach; ?>
                    </select>
                <?php endif; ?>
            </label>

            <!-- 2. NOMOR NOTA DINAS -->
            <label>Nomor Nota Dinas (Nomor ND dari Direktorat) *
                <input name="nomor_nota_dinas" required maxlength="180" placeholder="Contoh: 000.1.2/123/PEIPD">
            </label>

            <!-- 3. TANGGAL NOTA DINAS -->
            <label>Tanggal Nota Dinas *
                <input type="date" name="tanggal_nota_dinas" required value="<?=date('Y-m-d')?>">
            </label>

            <!-- PERIHAL SURAT INTERNAL -->
            <label class="wide">Perihal Surat Internal *
                <input name="perihal" required maxlength="500" placeholder="Perihal atau pokok surat / Nota Dinas">
            </label>

            <!-- TUJUAN / PENERIMA -->
            <label class="wide">Tujuan / Penerima Surat
                <input name="tujuan_nama" placeholder="Contoh: Gubernur / Sekretaris Jenderal / Ditjen Bina Keuda (Opsional, default: Sesuai Nota Dinas)">
            </label>

            <!-- 4. KETERANGAN -->
            <label class="wide">Keterangan / Informasi Surat
                <textarea name="keterangan" rows="3" placeholder="Tuliskan keterangan surat, catatan disposisi internal, atau informasi awal naskah..."></textarea>
                <div class="field-hint">Keterangan ini akan menjadi catatan awal pada Riwayat Keterangan Surat.</div>
            </label>

            <!-- 5. UPLOAD DOKUMEN -->
            <label class="wide" style="background:#f8fafc;border:1px dashed #cbd5e1;padding:16px;border-radius:8px">
                <b style="color:#1e293b;display:block;margin-bottom:4px">📎 Upload Dokumen Nota Dinas / Naskah Surat (PDF / Dokumen)</b>
                <input type="file" name="dokumen_nd" accept=".pdf,.doc,.docx,.jpg,.jpeg,.png">
                <div class="field-hint">PDF diutamakan. Maksimal 25 MB. Unggah jika berkas fisik/elektronik tersedia.</div>
            </label>
        </div>

        <!-- TOMBOL AKSI: SIMPAN, SIMPAN DAN TAMBAH BARU, RESET -->
        <div style="margin-top:22px;display:flex;gap:10px;align-items:center;flex-wrap:wrap;padding-top:16px;border-top:1px solid #e2e8f0">
            <button type="submit" name="submit_action" value="save" class="btn primary" style="padding:10px 22px">
                ✓ Simpan
            </button>
            <button type="submit" name="submit_action" value="save_and_new" class="btn" style="background:#0284c7;color:#fff;padding:10px 20px">
                + Simpan dan Tambah Baru
            </button>
            <button type="reset" class="btn" style="background:#f1f5f9;border:1px solid #cbd5e1;color:#475569;padding:10px 18px" onclick="if(!confirm('Reset formulir?')) return false;">
                ↺ Reset
            </button>
        </div>
    </form>
</section>

<?php require __DIR__ . '/includes/page_bottom.php'; ?>

