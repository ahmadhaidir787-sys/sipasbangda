<?php
declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';
require_login();
require_role_any(['SUPER_ADMIN', 'ADMIN_PERSURATAN']);

$title = 'Registrasi Surat Eksternal';
$active = 'surat_masuk';
$active_sub = 'registrasi';
$notice = flash_message('ok');
$error = '';

$canManage = has_any_role(['SUPER_ADMIN', 'ADMIN_PERSURATAN']);
if (!$canManage) {
    http_response_code(403);
    exit('Akses ditolak. Hanya Administrator dan Petugas Persuratan yang berwenang meregistrasi surat.');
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

// =============================================================================
// PROSES SIMPAN REGISTRASI SURAT MASUK
// =============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $suratDari      = trim($_POST['surat_dari'] ?? '');
    $nomorSurat     = trim($_POST['nomor_surat'] ?? '');
    $tanggalSurat   = $_POST['tanggal_surat'] ?? '';
    $tanggalTerima  = $_POST['tanggal_terima'] ?? date('Y-m-d');
    $perihal        = trim($_POST['perihal'] ?? '');
    $arahanMenteri  = trim($_POST['arahan_menteri'] ?? '');
    $arahanSekjen   = trim($_POST['arahan_sekjen_wamen'] ?? '');
    $sifatSurat     = $_POST['sifat_surat'] ?? 'BIASA';
    $mediaPenerimaan= $_POST['media_penerimaan'] ?? 'FISIK';
    $submitAction   = $_POST['submit_action'] ?? 'save'; // 'save' atau 'save_and_new'
    $pimpinan       = $_POST['pimpinan_pemberi_arahan'] ?? '';
    if (!in_array($pimpinan, ['DIRJEN', 'SESDITJEN', 'KASUBBAG_TUPIM'], true)) $pimpinan = '';

    if ($suratDari === '' || $nomorSurat === '' || !$tanggalSurat || !$tanggalTerima || $perihal === '') {
        $error = 'Field Surat Dari, Nomor Surat, Tanggal Surat, Tanggal Diterima, dan Perihal wajib diisi.';
    } else {
        // Validasi Upload Berkas Dokumen (PDF diutamakan)
        $uploadedFile = $_FILES['dokumen_surat'] ?? null;
        $hasFile = ($uploadedFile && $uploadedFile['error'] === UPLOAD_ERR_OK && $uploadedFile['size'] > 0);
        $allowedExts = ['pdf', 'doc', 'docx', 'jpg', 'jpeg', 'png'];

        if ($hasFile) {
            $ext = strtolower(pathinfo($uploadedFile['name'], PATHINFO_EXTENSION));
            if (!in_array($ext, $allowedExts, true)) {
                $error = 'Format file tidak didukung. Harap unggah berkas PDF atau dokumen scan surat.';
            } elseif ($uploadedFile['size'] > 25 * 1024 * 1024) {
                $error = 'Ukuran berkas melebihi batas 25 MB.';
            }
        }

        if (!$error) {
            try {
                $pdo->beginTransaction();

                // Generate Nomor Agenda Otomatis: 0001/L/YYYY
                [$agenda, $year, $seq] = generate_agenda_sm($pdo);

                $st = $pdo->prepare("
                    INSERT INTO surat_masuk (
                        nomor_agenda, tahun_agenda, urutan_agenda,
                        nomor_surat, tanggal_surat, tanggal_terima,
                        asal_nama, perihal,
                        arahan_menteri, arahan_sekjen_wamen,
                        sifat_surat, media_penerimaan,
                        pimpinan_pemberi_arahan, nomor_agenda_sesditjen,
                        status, perlu_tindak_lanjut, created_by
                    ) VALUES (
                        ?, ?, ?,
                        ?, ?, ?,
                        ?, ?,
                        ?, ?,
                        ?, ?,
                        ?, ?,
                        'DITERIMA', 1, ?
                    )
                ");
                $st->execute([
                    $agenda, $year, $seq,
                    $nomorSurat, $tanggalSurat, $tanggalTerima . ' ' . date('H:i:s'),
                    $suratDari, $perihal,
                    $arahanMenteri ?: null, $arahanSekjen ?: null,
                    $sifatSurat, $mediaPenerimaan,
                    $pimpinan ?: null, null,
                    $_SESSION['user']['id']
                ]);
                $newSmId = (int)$pdo->lastInsertId();

                // Nomor agenda Sesditjen dibuat otomatis (nomor agenda Dirjen = Nomor Agenda surat)
                $agendaPimpinan = null;
                if ($pimpinan === 'SESDITJEN') {
                    $agendaPimpinan = ensure_agenda_sesditjen($pdo, $newSmId);
                }

                // Simpan berkas hasil pemindaian surat jika ada
                if ($hasFile) {
                    $ext = strtolower(pathinfo($uploadedFile['name'], PATHINFO_EXTENSION));
                    $fileNameOnDisk = sprintf('sm_%d_%s_%s.%s', $newSmId, date('Ymd_His'), bin2hex(random_bytes(4)), $ext);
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
                            $newSmId,
                            $uploadedFile['name'],
                            $storageRelative,
                            $mime,
                            $fileSize,
                            $fileSha,
                            $_SESSION['user']['id']
                        ]);
                    }
                }

                // Catat riwayat status awal
                $h = $pdo->prepare("INSERT INTO surat_masuk_status_histories (surat_masuk_id, status_lama, status_baru, keterangan, changed_by) VALUES (?, NULL, 'DITERIMA', 'Registrasi surat eksternal di ULA', ?)");
                $h->execute([$newSmId, $_SESSION['user']['id']]);

                audit_log($pdo, 'CREATE', 'surat_masuk', $newSmId, [
                    'nomor_agenda' => $agenda,
                    'nomor_surat' => $nomorSurat,
                    'asal' => $suratDari,
                    'pimpinan_pemberi_arahan' => $pimpinan ?: null,
                    'nomor_agenda_pimpinan' => $agendaPimpinan
                ]);

                $pdo->commit();

                $msgAgenda = 'Nomor Agenda: ' . $agenda;
                if ($agendaPimpinan) {
                    $msgAgenda .= ' | Nomor Agenda Sesditjen: ' . $agendaPimpinan;
                }
                if ($submitAction === 'save_and_new') {
                    redirect_with('surat_masuk_registrasi.php', 'ok', 'Surat berhasil dicatat dengan ' . $msgAgenda . '. Silakan input surat berikutnya.');
                } else {
                    redirect_with('surat_masuk.php', 'ok', 'Surat berhasil dicatat dengan ' . $msgAgenda);
                }
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $error = 'Gagal menyimpan registrasi surat: ' . $e->getMessage();
            }
        }
    }
}

require __DIR__ . '/includes/page_top.php';
?>

<div style="display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:12px;margin-bottom:14px">
    <div>
        <h1 style="margin:0 0 4px;font-size:22px">Registrasi Surat Eksternal</h1>
        <p style="margin:0;color:#64748b;font-size:13px">
            Pencatatan naskah surat dinas eksternal yang diterima di Unit Layanan Administrasi (ULA) Ditjen Bina Pembangunan Daerah.
        </p>
    </div>
    <div>
        <a href="surat_masuk.php" class="btn" style="background:#fff;border:1px solid #cbd5e1;color:#334155">
            📋 Lihat Daftar Surat Eksternal
        </a>
    </div>
</div>

<?php if ($notice): ?><div class="notice"><?=e($notice)?></div><?php endif; ?>
<?php if ($error): ?><div class="notice err"><?=e($error)?></div><?php endif; ?>

<!-- FORM REGISTRASI SURAT EKSTERNAL (SESUAI RANCANGAN PERSURATAN ULA) -->
<section class="panel pad">
    <div style="background:#f0f7ff;border:1px solid #bfdbfe;border-radius:8px;padding:12px 16px;margin-bottom:20px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px">
        <div>
            <b style="color:#1e40af;font-size:13px">Nomor Agenda Surat Eksternal:</b>
            <span style="font-family:monospace;font-size:13px;background:#fff;padding:4px 10px;border-radius:5px;border:1px solid #93c5fd;color:#1d4ed8;font-weight:700;margin-left:8px">
                Otomatis oleh Sistem (Format: 0001/L/<?=date('Y')?>)
            </span>
        </div>
        <span style="font-size:12px;color:#64748b">
            ℹ️ Nomor agenda dibuat otomatis dan tidak dapat diubah manual oleh pengguna biasa.
        </span>
    </div>

    <form method="post" enctype="multipart/form-data" id="regForm">
        <input type="hidden" name="csrf_token" value="<?=e(csrf_token())?>">

        <div class="form-grid">
            <!-- 1. SURAT DARI -->
            <label>Surat Dari (Instansi / Pengirim) *
                <input name="surat_dari" required maxlength="200" placeholder="Contoh: Sekretariat Jenderal Kemendagri / Bappeda Prov. Jawa Barat" autofocus>
            </label>

            <!-- 2. NOMOR SURAT -->
            <label>Nomor Surat (Nomor pada Surat Asli) *
                <input name="nomor_surat" required maxlength="180" placeholder="Contoh: 100.2.1/1234/SJ">
            </label>

            <!-- 3. TANGGAL SURAT -->
            <label>Tanggal Surat *
                <input type="date" name="tanggal_surat" required value="<?=date('Y-m-d')?>">
            </label>

            <!-- 4. TANGGAL DITERIMA -->
            <label>Tanggal Diterima di ULA *
                <input type="date" name="tanggal_terima" required value="<?=date('Y-m-d')?>">
            </label>

            <!-- SIFAT & MEDIA PENERIMAAN -->
            <label>Sifat Surat
                <select name="sifat_surat">
                    <option value="BIASA">Biasa</option>
                    <option value="PENTING">Penting</option>
                    <option value="RAHASIA">Rahasia</option>
                    <option value="SANGAT_RAHASIA">Sangat Rahasia</option>
                </select>
            </label>

            <label>Media Penerimaan
                <select name="media_penerimaan">
                    <option value="FISIK">Fisik (Kurir / Meja Layanan)</option>
                    <option value="ELEKTRONIK">Elektronik (Email / TTE / Srikandi)</option>
                    <option value="LAINNYA">Lainnya</option>
                </select>
            </label>


            <!-- PIMPINAN PEMBERI ARAHAN -->
            <label>Pimpinan Pemberi Arahan
                <select name="pimpinan_pemberi_arahan" id="pimpinanPemberi">
                    <option value="" selected>— Belum ditentukan —</option>
                    <option value="DIRJEN" >Direktur Jenderal (Dirjen)</option>
                    <option value="SESDITJEN" >Sekretaris Ditjen (Sesditjen)</option>
                    <option value="KASUBBAG_TUPIM" >Kasubbag Tata Usaha Pimpinan</option>
                </select>
            </label>

            <div id="agendaPimpinanInfo" class="field-hint" style="display:none;align-self:end;background:#f1f5f9;border:1px solid #cbd5e1;border-radius:6px;padding:8px 12px">
                <span id="agendaPimpinanText"></span>
            </div>

            <!-- 5. PERIHAL -->
            <label class="wide">Perihal Surat *
                <textarea name="perihal" rows="2" required placeholder="Tuliskan perihal atau hal yang tercantum pada surat dinas"></textarea>
            </label>

            <!-- 6. ARAHAN MENTERI -->
            <label class="wide" style="background:#fefce8;border:1px solid #fde047;padding:14px;border-radius:8px">
                <b style="color:#854d0e;display:block;margin-bottom:4px">🏛️ Arahan Menteri (Jika Ada Catatan Khusus)</b>
                <textarea name="arahan_menteri" rows="2" placeholder="Catatan arahan atau disposisi dari Menteri"></textarea>
            </label>

            <!-- 7. ARAHAN SEKJEN / WAMEN -->
            <label class="wide" style="background:#f0fdf4;border:1px solid #bbf7d0;padding:14px;border-radius:8px">
                <b style="color:#166534;display:block;margin-bottom:4px">🏛️ Arahan Sekjen / Wamen (Jika Ada Catatan Khusus)</b>
                <textarea name="arahan_sekjen_wamen" rows="2" placeholder="Catatan arahan atau disposisi dari Sekjen / Wakil Menteri"></textarea>
            </label>

            <!-- 8. UPLOAD FILE -->
            <label class="wide" style="background:#f8fafc;border:1px dashed #cbd5e1;padding:16px;border-radius:8px">
                <b style="color:#1e293b;display:block;margin-bottom:4px">📎 Upload File Hasil Pemindaian Surat (PDF)</b>
                <input type="file" name="dokumen_surat" accept=".pdf,.doc,.docx,.jpg,.jpeg,.png">
                <div class="field-hint">PDF diutamakan (hasil scan surat lengkap). Maksimal 25 MB.</div>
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
            <button type="reset" class="btn" style="background:#f1f5f9;border:1px solid #cbd5e1;color:#475569;padding:10px 18px" onclick="if(!confirm('Reset seluruh isian form?')) return false;">
                ↺ Reset
            </button>
        </div>
    </form>
</section>

<script>
(function () {
    const sel = document.getElementById('pimpinanPemberi');
    const box = document.getElementById('agendaPimpinanInfo');
    const txt = document.getElementById('agendaPimpinanText');
    if (!sel || !box || !txt) return;
    function toggle() {
        const on = sel.value === 'SESDITJEN';
        box.style.display = on ? '' : 'none';
        if (on) txt.textContent = 'Nomor Agenda Sesditjen (format 0001/SET/L/2026) dibuat otomatis saat surat disimpan, urutannya terpisah dari Nomor Agenda surat.';
    }
    sel.addEventListener('change', toggle);
    toggle();
})();
</script>

<?php require __DIR__ . '/includes/page_bottom.php'; ?>

