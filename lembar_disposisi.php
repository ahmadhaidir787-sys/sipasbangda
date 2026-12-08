<?php
declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';
require_login();
require_role_any(['SUPER_ADMIN', 'ADMIN_PERSURATAN']);

$title = 'Lembar Disposisi';
$active = 'surat_masuk';
$active_sub = 'lembar_disposisi';
$notice = flash_message('ok');
$error = '';

$canManage = has_any_role(['SUPER_ADMIN', 'ADMIN_PERSURATAN']);

// Arahan Lanjut pada lembar disposisi Sekretaris Ditjen (harus sama persis dengan teks di cetak_disposisi_sesditjen.php)
$checkOptionsSes = [
    'Siapkan Bahan',
    'Kita Bicarakan',
    'Proses lebih lanjut/Ikuti Perkembangan',
    'Koordinasikan/Konfirmasikan/Dimonitor',
    'Siapkan Dukungan/Tanggapan/Saran',
    'Dampingi/Hadiri/Wakili/Tugaskan',
    'Telaah/Cermati/Beri Penjelasan/Laporkan',
    'Tunjuk/Edarkan',
    'Jadwalkan/Ingatkan Saya',
    'ACC/UMP/Arsip',
];

// Pilihan tujuan disposisi menurut pemberi arahan (kode unit; LAINNYA = semua unit aktif)
$direktorat = ['BANGDA_PEIPD', 'BANGDA_SUPD 1', 'BANGDA_SUPD 2', 'BANGDA_SUPD 3', 'BANGDA_SUPD 4'];
$tujuanPerPemberi = [
    'DIRJEN'         => array_merge(['BANGDA_SESDITJEN'], $direktorat),
    'SESDITJEN'      => array_merge(['KABAG_PERENCANAAN', 'KABAG_KEUANGAN', 'KOOR_PUU', 'KABAG_UMUM'], $direktorat),
    'KASUBBAG_TUPIM' => ['KABAG_LAINNYA', 'KASUBBAG_TU_PEIPD', 'KASUBBAG_TU_SUPD1', 'KASUBBAG_TU_SUPD2', 'KASUBBAG_TU_SUPD3', 'KASUBBAG_TU_SUPD4'],
    'LAINNYA'        => null,
];

// Pastikan unit/pejabat tujuan tingkat Bagian & Subbagian tersedia di master unit (idempoten)
try {
    $idOf = static function (PDO $pdo, string $code): int {
        $q = $pdo->prepare("SELECT id FROM units WHERE unit_code = ?");
        $q->execute([$code]);
        return (int)$q->fetchColumn();
    };
    $ditjenId = $idOf($pdo, 'DITJEN_BANGDA');
    $sesId = $idOf($pdo, 'BANGDA_SESDITJEN') ?: $ditjenId;
    $insU = $pdo->prepare("INSERT IGNORE INTO units (parent_id, unit_code, unit_name, level_unit, is_active) VALUES (?, ?, ?, 'INTERNAL', 1)");
    foreach ([
        ['KABAG_PERENCANAAN', 'Kepala Bagian Perencanaan', null],
        ['KABAG_KEUANGAN', 'Kepala Bagian Keuangan', null],
        ['KOOR_PUU', 'Koordinator pada Bidang PUU', null],
        ['KABAG_UMUM', 'Kepala Bagian Umum', null],
        ['KABAG_LAINNYA', 'Kepala Bagian (sesuai arahan pimpinan)', null],
        ['KASUBBAG_TU_PEIPD', 'Kasubbag TU Dit. PEIPD', 'BANGDA_PEIPD'],
        ['KASUBBAG_TU_SUPD1', 'Kasubbag TU Dit. SUPD I', 'BANGDA_SUPD 1'],
        ['KASUBBAG_TU_SUPD2', 'Kasubbag TU Dit. SUPD II', 'BANGDA_SUPD 2'],
        ['KASUBBAG_TU_SUPD3', 'Kasubbag TU Dit. SUPD III', 'BANGDA_SUPD 3'],
        ['KASUBBAG_TU_SUPD4', 'Kasubbag TU Dit. SUPD IV', 'BANGDA_SUPD 4'],
    ] as [$uc, $un, $parentCode]) {
        $pid = $parentCode ? ($idOf($pdo, $parentCode) ?: $ditjenId) : $sesId;
        $insU->execute([$pid ?: null, $uc, $un]);
    }
} catch (Throwable $e) {
    $error = 'Gagal menyiapkan master unit tujuan disposisi: ' . $e->getMessage();
}

// Kategori berkas disposisi dipisah per pemberi arahan (perluasan constraint kategori_file, idempoten)
$kategoriBerkasDisposisi = [
    'DIRJEN'         => 'DISPOSISI_DIRJEN',
    'SESDITJEN'      => 'DISPOSISI_SESDITJEN',
    'KASUBBAG_TUPIM' => 'DISPOSISI_TUPIM',
    'LAINNYA'        => 'DISPOSISI_LAINNYA',
];
try {
    $clause = (string)$pdo->query("SELECT CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'chk_sm_file_category'")->fetchColumn();
    if ($clause !== '' && strpos($clause, 'DISPOSISI_SESDITJEN') === false) {
        try {
            $pdo->exec("ALTER TABLE surat_masuk_files DROP CONSTRAINT chk_sm_file_category");
        } catch (Throwable $e1) {
            $pdo->exec("ALTER TABLE surat_masuk_files DROP CHECK chk_sm_file_category");
        }
        $pdo->exec("ALTER TABLE surat_masuk_files ADD CONSTRAINT chk_sm_file_category CHECK (kategori_file IN ('SURAT_ASLI','LAMPIRAN','DISPOSISI','DISPOSISI_DIRJEN','DISPOSISI_SESDITJEN','DISPOSISI_TUPIM','DISPOSISI_LAINNYA','BUKTI_TINDAK_LANJUT','LAINNYA'))");
    }
} catch (Throwable $e) {
    $error = 'Gagal memperbarui kategori berkas disposisi: ' . $e->getMessage();
}

// =============================================================================
// PILIHAN SURAT MASUK YANG AKAN DIDISPOSISIKAN
// =============================================================================
$selectedSmId = (int)($_GET['surat_masuk_id'] ?? 0);
$selectedSurat = null;

if ($selectedSmId > 0) {
    $st = $pdo->prepare("SELECT * FROM surat_masuk WHERE id = ?");
    $st->execute([$selectedSmId]);
    $selectedSurat = $st->fetch();
}

// =============================================================================
// PROSES PENYIMPANAN LEMBAR DISPOSISI
// =============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    if (!$canManage) {
        http_response_code(403);
        exit('Akses ditolak. Hanya Administrator dan Petugas Persuratan yang berwenang mencatat disposisi.');
    }

    $smId           = (int)($_POST['surat_masuk_id'] ?? 0);
    $tanggalDisp    = $_POST['tanggal_disposisi'] ?? date('Y-m-d');
    $tingkatArahan  = $_POST['tingkat_pemberi_arahan'] ?? 'DIRJEN';
    $namaPimpinan   = trim($_POST['nama_pemberi_arahan'] ?? '');
    $arahanPimpinan = trim($_POST['arahan_pimpinan'] ?? '');
    $instruksiText  = trim($_POST['instruksi_tindak_lanjut'] ?? '');
    $catatanText    = trim($_POST['catatan'] ?? '');
    $units          = array_values(array_unique(array_filter(array_map('intval', $_POST['unit_ids'] ?? []))));
    $instruksiPilihan = $_POST['instruksi_checklist'] ?? [];

    // Gabungkan instruksi checklist dan textarea
    $fullInstruksi = '';
    if (!empty($instruksiPilihan) && is_array($instruksiPilihan)) {
        $fullInstruksi .= "Petunjuk Checklist:\n- " . implode("\n- ", array_map('strip_tags', $instruksiPilihan)) . "\n\n";
    }
    if ($arahanPimpinan !== '') {
        $fullInstruksi .= "Arahan Pimpinan:\n" . $arahanPimpinan . "\n\n";
    }
    if ($instruksiText !== '') {
        $fullInstruksi .= "Instruksi/Tindak Lanjut:\n" . $instruksiText;
    }
    $fullInstruksi = trim($fullInstruksi);

    // Validasi: unit tujuan harus sesuai dengan pemberi arahan
    if (!empty($units) && array_key_exists($tingkatArahan, $tujuanPerPemberi) && $tujuanPerPemberi[$tingkatArahan] !== null) {
        $inU = implode(',', array_map('intval', $units));
        $codesPosted = array_column($pdo->query("SELECT unit_code FROM units WHERE id IN ($inU)")->fetchAll(), 'unit_code');
        if (array_diff($codesPosted, $tujuanPerPemberi[$tingkatArahan])) {
            $units = [];
        }
    }

    if ($smId <= 0 || empty($units) || $namaPimpinan === '' || $fullInstruksi === '') {
        $error = 'Pilih surat eksternal, minimal satu unit tujuan, nama pimpinan, dan isi instruksi/arahan disposisi.';
    } else {
        // Validasi upload file lembar disposisi fisik (PDF/JPG/PNG)
        $uploadedFile = $_FILES['file_disposisi'] ?? null;
        $hasFile = ($uploadedFile && $uploadedFile['error'] === UPLOAD_ERR_OK && $uploadedFile['size'] > 0);
        $allowedExts = ['pdf', 'jpg', 'jpeg', 'png'];

        if ($hasFile) {
            $ext = strtolower(pathinfo($uploadedFile['name'], PATHINFO_EXTENSION));
            if (!in_array($ext, $allowedExts, true)) {
                $error = 'Format file tidak didukung. Harap unggah berkas PDF, JPG, atau PNG.';
            } elseif ($uploadedFile['size'] > 25 * 1024 * 1024) {
                $error = 'Ukuran berkas disposisi melebihi batas 25 MB.';
            }
        }

        if (!$error) {
            try {
                $movedPath = null;
                $pdo->beginTransaction();

                $chkSurat = $pdo->prepare("SELECT id, status, nomor_agenda FROM surat_masuk WHERE id = ? FOR UPDATE");
                $chkSurat->execute([$smId]);
                $suratRow = $chkSurat->fetch();
                if (!$suratRow) {
                    throw new RuntimeException('Surat eksternal tidak ditemukan.');
                }

                // 0. Nomor agenda otomatis menurut pemberi arahan (Sesditjen: 0001/SET/L/2026; Dirjen memakai Nomor Agenda surat).
                //    Satu surat memakai satu nomor per unit: bila surat sudah bernomor, nomor itu dipakai ulang.
                $noAgendaSes = '';
                if ($tingkatArahan === 'SESDITJEN') {
                    $noAgendaSes = ensure_agenda_sesditjen($pdo, $smId);
                }

                // 1. Simpan lembar disposisi
                $stD = $pdo->prepare("
                    INSERT INTO disposisi (
                        surat_masuk_id, tingkat_pemberi_arahan, nomor_agenda_sesditjen, tanggal_disposisi,
                        nama_pemberi_arahan, instruksi, batas_waktu_default, dicatat_oleh
                    ) VALUES (
                        ?, ?, ?, ?,
                        ?, ?, ?, ?
                    )
                ");
                $stD->execute([
                    $smId,
                    $tingkatArahan,
                    $noAgendaSes !== '' ? $noAgendaSes : null,
                    $tanggalDisp . ' ' . date('H:i:s'),
                    $namaPimpinan,
                    $fullInstruksi . ($catatanText !== '' ? "\n\nCatatan Tambahan:\n" . $catatanText : ''),
                    date('Y-m-d', strtotime('+7 days')),
                    $_SESSION['user']['id']
                ]);
                $dispId = (int)$pdo->lastInsertId();

                // 2. Distribusikan ke unit-unit tujuan
                $stTuj = $pdo->prepare("INSERT INTO disposisi_tujuan (disposisi_id, unit_id, batas_waktu, status) VALUES (?, ?, ?, 'DIDISTRIBUSIKAN')");
                foreach ($units as $uid) {
                    $stTuj->execute([$dispId, $uid, date('Y-m-d', strtotime('+7 days'))]);
                }

                // 3. Simpan file lembar disposisi jika ada
                if ($hasFile) {
                    $ext = strtolower(pathinfo($uploadedFile['name'], PATHINFO_EXTENSION));
                    $fileNameOnDisk = sprintf('disp_%d_%s_%s.%s', $dispId, date('Ymd_His'), bin2hex(random_bytes(4)), $ext);
                    $targetDir = __DIR__ . '/storage/uploads/surat_masuk';
                    if (!is_dir($targetDir)) mkdir($targetDir, 0755, true);

                    $targetPath = $targetDir . '/' . $fileNameOnDisk;
                    $storageRelative = 'storage/uploads/surat_masuk/' . $fileNameOnDisk;

                    if (move_uploaded_file($uploadedFile['tmp_name'], $targetPath)) {
                        $movedPath = $targetPath;

                        // Nomor versi berikutnya untuk kategori DISPOSISI pada surat ini
                        $kategoriFile = $kategoriBerkasDisposisi[$tingkatArahan] ?? 'DISPOSISI_LAINNYA';
                        $stVer = $pdo->prepare("SELECT COALESCE(MAX(version_no), 0) + 1 FROM surat_masuk_files WHERE surat_masuk_id = ? AND kategori_file = ?");
                        $stVer->execute([$smId, $kategoriFile]);
                        $nextVersion = (int)$stVer->fetchColumn();

                        $stFile = $pdo->prepare("
                            INSERT INTO surat_masuk_files (
                                surat_masuk_id, kategori_file, original_name,
                                storage_path, mime_type, size_bytes, sha256,
                                version_no, uploaded_by
                            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                        ");
                        $stFile->execute([
                            $smId,
                            $kategoriFile,
                            $uploadedFile['name'],
                            $storageRelative,
                            mime_content_type($targetPath) ?: 'application/pdf',
                            filesize($targetPath),
                            hash_file('sha256', $targetPath) ?: null,
                            $nextVersion,
                            $_SESSION['user']['id']
                        ]);
                    }
                }

                // 4. Perbarui status surat masuk menjadi DIDISPOSISIKAN
                $pdo->prepare("UPDATE surat_masuk SET status = 'DIDISPOSISIKAN' WHERE id = ?")->execute([$smId]);

                $pdo->prepare("
                    INSERT INTO surat_masuk_status_histories (
                        surat_masuk_id, status_lama, status_baru, keterangan, changed_by
                    ) VALUES (?, ?, 'DIDISPOSISIKAN', ?, ?)
                ")->execute([
                    $smId,
                    $suratRow['status'],
                    'Lembar Disposisi (' . $tingkatArahan . ') dicatat dan didistribusikan ke ' . count($units) . ' unit',
                    $_SESSION['user']['id']
                ]);

                audit_log($pdo, 'CREATE_DISPOSISI', 'disposisi', $dispId, [
                    'surat_masuk_id' => $smId,
                    'nomor_agenda' => $suratRow['nomor_agenda'],
                    'tingkat' => $tingkatArahan,
                    'nomor_agenda_sesditjen' => $noAgendaSes !== '' ? $noAgendaSes : null,
                    'units_count' => count($units)
                ]);

                $pdo->commit();
                $infoAgenda = $noAgendaSes !== '' ? ' (No. Agenda Sesditjen: ' . $noAgendaSes . ')' : '';
                redirect_with('lembar_disposisi.php?surat_masuk_id=' . $smId, 'ok', 'Lembar Disposisi untuk surat ' . $suratRow['nomor_agenda'] . $infoAgenda . ' berhasil disimpan dan didistribusikan.');
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                if (!empty($movedPath) && is_file($movedPath)) @unlink($movedPath);
                $error = 'Gagal menyimpan lembar disposisi: ' . $e->getMessage();
            }
        }
    }
}

// Master unit aktif; tampilan difilter menurut pemberi arahan di sisi form
$unitsEselon2 = $pdo->query("
    SELECT id, unit_code, unit_name, level_unit
    FROM units
    WHERE is_active = 1
    ORDER BY FIELD(unit_code,
        'BANGDA_SESDITJEN', 'KABAG_PERENCANAAN', 'KABAG_KEUANGAN', 'KOOR_PUU', 'KABAG_UMUM', 'KABAG_LAINNYA',
        'BANGDA_PEIPD', 'BANGDA_SUPD 1', 'BANGDA_SUPD 2', 'BANGDA_SUPD 3', 'BANGDA_SUPD 4',
        'KASUBBAG_TU_PEIPD', 'KASUBBAG_TU_SUPD1', 'KASUBBAG_TU_SUPD2', 'KASUBBAG_TU_SUPD3', 'KASUBBAG_TU_SUPD4'
    ) = 0, FIELD(unit_code,
        'BANGDA_SESDITJEN', 'KABAG_PERENCANAAN', 'KABAG_KEUANGAN', 'KOOR_PUU', 'KABAG_UMUM', 'KABAG_LAINNYA',
        'BANGDA_PEIPD', 'BANGDA_SUPD 1', 'BANGDA_SUPD 2', 'BANGDA_SUPD 3', 'BANGDA_SUPD 4',
        'KASUBBAG_TU_PEIPD', 'KASUBBAG_TU_SUPD1', 'KASUBBAG_TU_SUPD2', 'KASUBBAG_TU_SUPD3', 'KASUBBAG_TU_SUPD4'
    ), unit_name ASC
")->fetchAll();

// Daftar Surat Masuk Aktif untuk Dropdown Pilihan
$daftarSuratMasuk = $pdo->query("
    SELECT id, nomor_agenda, nomor_surat, asal_nama, perihal, status 
    FROM surat_masuk 
    WHERE status NOT IN ('DIBATALKAN', 'DITUTUP') 
    ORDER BY tanggal_terima DESC, id DESC 
    LIMIT 250
")->fetchAll();

// Riwayat Lembar Disposisi untuk Surat Terpilih
$existingDisposisi = [];
if ($selectedSmId > 0) {
    $stEx = $pdo->prepare("
        SELECT d.*, u.name AS nama_pencatat
        FROM disposisi d
        LEFT JOIN users u ON u.id = d.dicatat_oleh
        WHERE d.surat_masuk_id = ?
        ORDER BY d.tanggal_disposisi DESC, d.id DESC
    ");
    $stEx->execute([$selectedSmId]);
    $dispRows = $stEx->fetchAll();

    foreach ($dispRows as &$dr) {
        $stT = $pdo->prepare("
            SELECT dt.status AS status_target, u.unit_name, u.unit_code
            FROM disposisi_tujuan dt
            JOIN units u ON u.id = dt.unit_id
            WHERE dt.disposisi_id = ?
        ");
        $stT->execute([$dr['id']]);
        $dr['targets'] = $stT->fetchAll();
    }
    unset($dr);
    $existingDisposisi = $dispRows;
}

// Berkas lembar disposisi yang sudah diunggah untuk surat ini
$uploadedDispFiles = [];
if ($selectedSmId > 0) {
    $stF = $pdo->prepare("
        SELECT * FROM surat_masuk_files 
        WHERE surat_masuk_id = ? AND (kategori_file LIKE 'DISPOSISI%' OR kategori_file = 'SURAT_ASLI')
        ORDER BY id DESC
    ");
    $stF->execute([$selectedSmId]);
    $uploadedDispFiles = $stF->fetchAll();
}

require __DIR__ . '/includes/page_top.php';
?>

<div style="display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:12px;margin-bottom:14px">
    <div>
        <h1 style="margin:0 0 4px;font-size:22px">Lembar Disposisi Surat Eksternal</h1>
        <p style="margin:0;color:#64748b;font-size:13px">
            Pencatatan instruksi pimpinan, distribusi ke unit pengolah Eselon I/II, pratinjau data registrasi, dan cetak lembar disposisi kedinasan.
        </p>
    </div>
    <?php if ($selectedSmId > 0): ?>
        <div style="display:flex;gap:8px">
            <a href="cetak_disposisi.php?id=<?=$selectedSmId?>" target="_blank" class="btn" style="background:#16a34a;color:#fff">
                🖨️ Cetak Lembar Disposisi
            </a>
            <a href="surat_masuk.php" class="btn" style="background:#fff;border:1px solid #cbd5e1;color:#334155">
                📋 Daftar Surat Eksternal
            </a>
        </div>
    <?php endif; ?>
</div>

<?php if ($notice): ?><div class="notice"><?=e($notice)?></div><?php endif; ?>
<?php if ($error): ?><div class="notice err"><?=e($error)?></div><?php endif; ?>

<!-- 1. PEMILIHAN SURAT EKSTERNAL YANG AKAN DIDISPOSISIKAN -->
<section class="panel pad" style="margin-bottom:20px">
    <label style="font-weight:700;font-size:14px;color:#0f172a;display:block;margin-bottom:8px">
        Pilih Surat Eksternal yang Didisposisikan:
    </label>
    <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
        <select id="pilihSuratSelect" style="flex:1;min-width:320px;padding:10px;border-radius:7px;border:1px solid #cbd5e1;font-size:13px" onchange="if(this.value) window.location.href='lembar_disposisi.php?surat_masuk_id='+this.value">
            <option value="">-- Pilih Surat Eksternal untuk Mengisi / Melihat Lembar Disposisi --</option>
            <?php foreach ($daftarSuratMasuk as $smItem): ?>
                <option value="<?=$smItem['id']?>" <?=($selectedSmId === (int)$smItem['id']) ? 'selected' : ''?>>
                    <?=e($smItem['nomor_agenda'] . ' — ' . $smItem['asal_nama'] . ' — ' . $smItem['nomor_surat'] . ' (' . mb_strimwidth($smItem['perihal'], 0, 45, '...') . ')')?>
                </option>
            <?php endforeach; ?>
        </select>
        <?php if ($selectedSmId > 0): ?>
            <a href="lembar_disposisi.php" class="btn" style="background:#f1f5f9;border:1px solid #cbd5e1;color:#475569">
                Reset Pilihan
            </a>
        <?php endif; ?>
    </div>
</section>

<!-- 2. DATA YANG DITAMPILKAN OTOMATIS DARI REGISTRASI SURAT MASUK -->
<?php if ($selectedSurat): ?>
<div style="background:#fff;border:1px solid #bfdbfe;border-left:5px solid #2563eb;border-radius:9px;padding:18px 22px;margin-bottom:22px;box-shadow:0 1px 4px rgba(0,0,0,0.04)">
    <div style="display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:10px;margin-bottom:12px">
        <div>
            <span style="font-family:monospace;font-size:14px;font-weight:700;background:#dbeafe;color:#1e40af;padding:3px 8px;border-radius:4px">
                <?=e($selectedSurat['nomor_agenda'])?>
            </span>
            <span class="status blue" style="margin-left:8px"><?=e(status_text($selectedSurat['status']))?></span>
            <h3 style="margin:8px 0 4px;font-size:16px;color:#0f172a"><?=e($selectedSurat['perihal'])?></h3>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap">
            <a href="cetak_disposisi.php?id=<?=$selectedSurat['id']?>" target="_blank" class="btn small" style="background:#2563eb;color:#fff"
               title="Format lembar mengikuti Pimpinan Pemberi Arahan pada registrasi surat (Dirjen / Sesditjen / Kasubbag TU Pimpinan)">
                🖨️ Cetak Lembar Disposisi
            </a>
        </div>
    </div>

    <!-- TABEL DATA OTOMATIS REGISTRASI -->
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:12px;background:#f8fafc;padding:12px 16px;border-radius:6px;border:1px solid #e2e8f0;font-size:13px">
        <div>
            <span class="muted" style="display:block;font-size:11px">Surat Dari (Pengirim):</span>
            <b style="color:#0f172a"><?=e($selectedSurat['asal_nama'])?></b>
        </div>
        <div>
            <span class="muted" style="display:block;font-size:11px">Nomor Surat Asli:</span>
            <b style="color:#0f172a"><?=e($selectedSurat['nomor_surat'])?></b>
        </div>
        <div>
            <span class="muted" style="display:block;font-size:11px">Tanggal Surat:</span>
            <b><?=date('d F Y', strtotime($selectedSurat['tanggal_surat']))?></b>
        </div>
        <div>
            <span class="muted" style="display:block;font-size:11px">Tanggal Diterima ULA:</span>
            <b><?=date('d F Y', strtotime($selectedSurat['tanggal_terima']))?></b>
        </div>
    </div>

    <!-- Catatan Arahan Menteri & Sekjen/Wamen (Jika ada) -->
    <?php if (!empty($selectedSurat['arahan_menteri']) || !empty($selectedSurat['arahan_sekjen_wamen'])): ?>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:10px;margin-top:12px">
            <?php if (!empty($selectedSurat['arahan_menteri'])): ?>
                <div style="background:#fefce8;color:#854d0e;padding:8px 12px;border-radius:6px;font-size:12px;border:1px solid #fef08a">
                    <b>🏛️ Arahan Menteri:</b> <?=e($selectedSurat['arahan_menteri'])?>
                </div>
            <?php endif; ?>
            <?php if (!empty($selectedSurat['arahan_sekjen_wamen'])): ?>
                <div style="background:#f0fdf4;color:#166534;padding:8px 12px;border-radius:6px;font-size:12px;border:1px solid #bbf7d0">
                    <b>🏛️ Arahan Sekjen / Wamen:</b> <?=e($selectedSurat['arahan_sekjen_wamen'])?>
                </div>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</div>
<?php endif; ?>

<!-- 3. LIHAT KEMBALI DISPOSISI YANG SUDAH PERNAH DISIMPAN -->
<?php if ($selectedSmId > 0 && !empty($existingDisposisi)): ?>
<section class="panel pad" style="margin-bottom:22px">
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px">
        <div>
            <h2 style="margin:0 0 2px;font-size:16px">Lembar Disposisi yang Sudah Tercatat (<?=count($existingDisposisi)?>)</h2>
            <p class="muted" style="margin:0;font-size:12px">Riwayat arahan pimpinan yang telah disimpan untuk surat ini.</p>
        </div>
    </div>

    <div style="display:flex;flex-direction:column;gap:12px">
        <?php foreach ($existingDisposisi as $ed): ?>
            <div style="background:#fff;border:1px solid #cbd5e1;border-radius:8px;padding:16px;box-shadow:0 1px 3px rgba(0,0,0,0.03)">
                <div style="display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:8px;margin-bottom:8px">
                    <div>
                        <span style="font-size:11px;font-weight:700;padding:2px 8px;border-radius:12px;background:#dbeafe;color:#1e40af">
                            <?=e($ed['tingkat_pemberi_arahan'])?>
                        </span>
                        <b style="font-size:14px;color:#0f172a;margin-left:6px"><?=e($ed['nama_pemberi_arahan'])?></b>
                        <?php if (!empty($ed['nomor_agenda_sesditjen'])): ?>
                            <span style="font-size:11px;font-weight:700;padding:2px 8px;border-radius:12px;background:#dcfce7;color:#166534;margin-left:6px">
                                No. Agenda Sesditjen: <?=e($ed['nomor_agenda_sesditjen'])?>
                            </span>
                        <?php endif; ?>
                    </div>
                    <div style="font-size:12px;color:#64748b">
                        📅 <?=date('d M Y, H:i', strtotime($ed['tanggal_disposisi']))?>
                    </div>
                </div>

                <div style="background:#f8fafc;border-left:3px solid #2563eb;padding:10px 14px;border-radius:4px;margin-bottom:10px">
                    <b style="font-size:12px;color:#475569;display:block;margin-bottom:4px">Isi Arahan & Instruksi:</b>
                    <div style="font-size:13px;color:#1e293b;white-space:pre-wrap;line-height:1.5"><?=e($ed['instruksi'])?></div>
                </div>

                <div style="font-size:12px;color:#475569">
                    <b>Diteruskan Kepada:</b>
                    <?php foreach ($ed['targets'] as $tgt): ?>
                        <span style="display:inline-block;background:#e2e8f0;padding:2px 8px;border-radius:4px;font-weight:600;margin:2px 4px;font-size:11px">
                            <?=e($tgt['unit_name'])?>
                        </span>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
</section>
<?php endif; ?>

<!-- 4. FORM DATA YANG DIINPUT SETELAH DISPOSISI PIMPINAN -->
<?php if ($canManage): ?>
<section class="panel pad">
    <h2 style="margin-top:0">
        <?= $selectedSurat ? 'Input Lembar Disposisi: ' . e($selectedSurat['nomor_agenda']) : 'Input Lembar Disposisi Pimpinan' ?>
    </h2>
    <p class="muted" style="font-size:13px;margin:0 0 16px">
        Catat tanggal disposisi, arahan pimpinan, pilih unit tujuan penerima disposisi, petunjuk tindak lanjut, dan unggah berkas disposisi bertanda tangan.
    </p>

    <form method="post" enctype="multipart/form-data">
        <input type="hidden" name="csrf_token" value="<?=e(csrf_token())?>">

        <?php if (!$selectedSurat): ?>
            <div style="margin-bottom:16px">
                <label>Pilih Surat Eksternal Terlebih Dahulu *
                    <select name="surat_masuk_id" required>
                        <option value="">-- Pilih Surat Eksternal --</option>
                        <?php foreach ($daftarSuratMasuk as $smItem): ?>
                            <option value="<?=$smItem['id']?>">
                                <?=e($smItem['nomor_agenda'] . ' — ' . $smItem['asal_nama'] . ' — ' . $smItem['perihal'])?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </label>
            </div>
        <?php else: ?>
            <input type="hidden" name="surat_masuk_id" value="<?=$selectedSurat['id']?>">
        <?php endif; ?>

        <div class="form-grid">
            <!-- FIELD: TANGGAL DISPOSISI -->
            <label>Tanggal Disposisi *
                <input type="date" name="tanggal_disposisi" required value="<?=date('Y-m-d')?>">
            </label>

            <!-- TINGKAT & NAMA PEMBERI ARAHAN -->
            <label>Tingkat Pemberi Arahan *
                <select name="tingkat_pemberi_arahan" id="tingkatPemberi" required>
                    <option value="DIRJEN">Direktur Jenderal (Dirjen)</option>
                    <option value="SESDITJEN">Sekretaris Ditjen (Sesditjen)</option>
                    <option value="KASUBBAG_TUPIM">Kasubbag Tata Usaha Pimpinan</option>
                    <option value="LAINNYA">Pimpinan Lainnya</option>
                </select>
            </label>

            <div id="wrapAgendaSes" class="field-hint" style="display:none;align-self:end;background:#f1f5f9;border:1px solid #cbd5e1;border-radius:6px;padding:8px 12px">
                <span id="agendaAutoText"></span>
            </div>

            <label class="wide">Nama Pejabat / Pimpinan Pemberi Arahan *
                <input name="nama_pemberi_arahan" id="namaPemberi" required placeholder="Contoh: Dr. Ir. Restuardy Daud, M.Sc., CGRE" value="Dr. Ir. Restuardy Daud, M.Sc., CGRE">
            </label>

            <!-- FIELD: DISPOSISI / ARAHAN PIMPINAN -->
            <label class="wide">Disposisi / Arahan Pimpinan *
                <textarea name="arahan_pimpinan" rows="3" required placeholder="Tuliskan arahan pokok pimpinan terhadap surat ini"></textarea>
            </label>

            <!-- FIELD: DITERUSKAN KEPADA (PILIHAN UNIT/PEJABAT) -->
            <div class="wide" style="background:#f8fafc;border:1px solid #cbd5e1;padding:16px;border-radius:8px">
                <b style="font-size:13px;color:#0f172a;display:block;margin-bottom:6px">
                    Diteruskan Kepada (Pilihan Unit / Pejabat Ditjen Bina Bangda) * :
                </b>
                <span class="muted" style="font-size:12px;display:block;margin-bottom:12px">
                    Dapat memilih lebih dari satu. Pilihan menyesuaikan Tingkat Pemberi Arahan di atas.
                </span>

                <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:10px">
                    <?php foreach ($unitsEselon2 as $u):
                        $allowedFor = [];
                        foreach ($tujuanPerPemberi as $tk => $codes) {
                            if ($codes === null || in_array($u['unit_code'], $codes, true)) $allowedFor[] = $tk;
                        }
                    ?>
                        <label class="unit-card" data-tingkat="<?=e(implode(',', $allowedFor))?>" style="display:flex;align-items:flex-start;gap:8px;background:#fff;border:1px solid #cbd5e1;padding:10px 12px;border-radius:6px;cursor:pointer;margin:0">
                            <input type="checkbox" name="unit_ids[]" value="<?=$u['id']?>" style="width:auto;margin-top:3px">
                            <div>
                                <b style="font-size:13px;color:#1e293b"><?=e($u['unit_name'])?></b>
                                <small style="display:block;color:#64748b;font-size:11px">Kode: <?=e($u['unit_code'])?></small>
                            </div>
                        </label>
                    <?php endforeach; ?>
                </div>
            </div>

            <!-- FIELD: INSTRUKSI / TINDAK LANJUT (CHECKLIST & TEXTAREA) -->
            <div class="wide" style="background:#fff;border:1px solid #cbd5e1;padding:16px;border-radius:8px">
                <b style="font-size:13px;color:#0f172a;display:block;margin-bottom:8px">
                    Arahan Lanjut:
                </b>
                <div id="checkDirjen" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:8px;margin-bottom:12px">
                    <?php 
                    $checkOptions = [
                        'Sangat Segera',
                        'Segera',
                        'Buat Tanggapan dan Saran',
                        'Telaah dan Laporkan',
                        'Proses lebih lanjut sesuai ketentuan',
                        'Teliti / Cermati',
                        'Ikuti Perkembangannya',
                        'Koordinasikan / Konfirmasikan',
                        'Bicarakan dengan saya',
                        'Siapkan Bahan',
                        'Dampingi / Wakili / Tugaskan yang Kompeten dan Laporkan',
                        'Jadwalkan',
                        'ACC / Ingatkan / Diterima / UMP',
                        'Edarkan / File / Simpan'
                    ];
                    foreach ($checkOptions as $idx => $opt):
                    ?>
                        <label style="display:flex;align-items:center;gap:8px;font-size:12px;cursor:pointer;margin:0">
                            <input type="checkbox" name="instruksi_checklist[]" value="<?=e($opt)?>" style="width:auto">
                            <span><?=e($opt)?></span>
                        </label>
                    <?php endforeach; ?>
                </div>
                <!-- Arahan Lanjut khusus lembar disposisi Sekretaris Ditjen (tampil bila pemberi arahan = Sesditjen) -->
                <div id="checkSes" style="display:none;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:8px;margin-bottom:12px">
                    <?php foreach ($checkOptionsSes as $opt): ?>
                        <label style="display:flex;align-items:center;gap:8px;font-size:12px;cursor:pointer;margin:0">
                            <input type="checkbox" name="instruksi_checklist[]" value="<?=e($opt)?>" style="width:auto" disabled>
                            <span><?=e($opt)?></span>
                        </label>
                    <?php endforeach; ?>
                </div>

                <label style="margin-top:8px">Uraian Instruksi / Petunjuk Tambahan (Opsional)
                    <textarea name="instruksi_tindak_lanjut" rows="2" placeholder="Catatan instruksi atau petunjuk teknis lebih lanjut..."></textarea>
                </label>
            </div>

            <!-- FIELD: CATATAN TAMBAHAN -->
            <label class="wide">Catatan Tambahan
                <textarea name="catatan" rows="2" placeholder="Catatan khusus lainnya (jika ada)"></textarea>
            </label>

            <!-- FIELD: UPLOAD FILE DISPOSISI (PDF/JPG/PNG) -->
            <label class="wide" style="background:#f8fafc;border:1px dashed #cbd5e1;padding:16px;border-radius:8px">
                <b style="color:#1e293b;display:block;margin-bottom:4px">📎 Upload File Hasil Scan Lembar Disposisi (PDF / JPG / PNG)</b>
                <input type="file" name="file_disposisi" accept=".pdf,.jpg,.jpeg,.png">
                <div class="field-hint">Upload hasil scan lembar disposisi yang sudah diparaf atau ditandatangani basah oleh pimpinan.</div>
            </label>
        </div>

        <div style="margin-top:20px;display:flex;gap:10px;align-items:center;flex-wrap:wrap;padding-top:16px;border-top:1px solid #e2e8f0">
            <button type="submit" class="btn primary" style="padding:10px 22px">
                💾 Simpan Lembar Disposisi
            </button>
            <?php if ($selectedSmId > 0): ?>
                <a href="cetak_disposisi.php?id=<?=$selectedSmId?>" target="_blank" class="btn" style="background:#16a34a;color:#fff;padding:10px 18px">
                    🖨️ Cetak Disposisi
                </a>
            <?php endif; ?>
        </div>
    </form>
</section>
<?php endif; ?>

<script>
(function () {
    const sel = document.getElementById('tingkatPemberi');
    if (!sel) return;
    function applyTujuan() {
        const t = sel.value;
        document.querySelectorAll('.unit-card').forEach(card => {
            const ok = card.dataset.tingkat.split(',').includes(t);
            card.style.display = ok ? 'flex' : 'none';
            const cb = card.querySelector('input[type=checkbox]');
            cb.disabled = !ok;
            if (!ok) cb.checked = false;
        });
    }
    const namaPejabat = {
        'DIRJEN': 'Dr. Ir. Restuardy Daud, M.Sc., CGRE',
        'SESDITJEN': 'Drs. Maddaremmeng, M.Si',
        'KASUBBAG_TUPIM': 'Hasan Basri, S.STP., M.Tr.I.P',
        'LAINNYA': ''
    };
    const namaInput = document.getElementById('namaPemberi');
    function applyNama() {
        if (!namaInput) return;
        namaInput.value = namaPejabat[sel.value] ?? '';
        namaInput.placeholder = sel.value === 'LAINNYA' ? 'Ketik nama pejabat pemberi arahan' : '';
    }
    const wrapSes = document.getElementById('wrapAgendaSes');
    const textSes = document.getElementById('agendaAutoText');
    function applyAgendaSes() {
        const on = sel.value === 'SESDITJEN';
        wrapSes.style.display = on ? '' : 'none';
        if (on) textSes.textContent = 'No. Agenda Sesditjen (format 0001/SET/L/2026) dibuat otomatis saat disposisi disimpan, urutannya terpisah dari Nomor Agenda surat.';
    }
    const gDirjen = document.getElementById('checkDirjen');
    const gSes = document.getElementById('checkSes');
    function applyChecklist() {
        const ses = sel.value === 'SESDITJEN';
        if (!gDirjen || !gSes) return;
        gSes.style.display = ses ? 'grid' : 'none';
        gDirjen.style.display = ses ? 'none' : 'grid';
        gSes.querySelectorAll('input').forEach(function (i) { i.disabled = !ses; if (!ses) i.checked = false; });
        gDirjen.querySelectorAll('input').forEach(function (i) { i.disabled = ses; if (ses) i.checked = false; });
    }
    sel.addEventListener('change', function () { applyTujuan(); applyNama(); applyAgendaSes(); applyChecklist(); });
    applyChecklist();
    applyTujuan();
    applyAgendaSes();
})();
</script>

<?php require __DIR__ . '/includes/page_bottom.php'; ?>

