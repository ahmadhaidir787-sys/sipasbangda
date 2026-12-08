<?php
declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';
require_login();

$title = 'Riwayat Keterangan Surat Internal';
$active = 'surat_keluar';
$active_sub = 'riwayat';
$notice = flash_message('ok');
$error = '';

$canManage = has_any_role(['SUPER_ADMIN', 'ADMIN_PERSURATAN', 'OPERATOR_UNIT']);
$isOperatorUnit = is_operator_unit();

$selectedSkId = (int)($_GET['id'] ?? 0);
$selectedSurat = null;

if ($selectedSkId > 0) {
    $st = $pdo->prepare("
        SELECT sk.*, up.unit_name AS nama_unit_pengolah, up.unit_code AS kode_unit_pengolah,
            (SELECT f.id FROM surat_keluar_files f WHERE f.surat_keluar_id = sk.id ORDER BY f.id DESC LIMIT 1) AS file_id,
            (SELECT f.original_name FROM surat_keluar_files f WHERE f.surat_keluar_id = sk.id ORDER BY f.id DESC LIMIT 1) AS file_name
        FROM surat_keluar sk
        LEFT JOIN units up ON up.id = sk.unit_pengolah_id
        WHERE sk.id = ?
    ");
    $st->execute([$selectedSkId]);
    $selectedSurat = $st->fetch();
    if ($selectedSurat && $isOperatorUnit && (int)$selectedSurat['unit_pengolah_id'] !== user_unit_id()) {
        http_response_code(403);
        exit('Akses ditolak. Anda hanya berwenang melihat riwayat surat internal milik unit Anda sendiri.');
    }
}

// =============================================================================
// PROSES TAMBAH CATATAN KETERANGAN BARU (TIDAK MENGHAPUS CATATAN LAMA)
// =============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    if (!$canManage) {
        http_response_code(403);
        exit('Akses ditolak. Hanya Administrator dan Petugas Persuratan yang berwenang mencatat riwayat.');
    }

    $skId      = (int)($_POST['surat_keluar_id'] ?? 0);
    $kategoriOpsi = ['Diperiksa', 'Selesai', 'Dikembalikan'];
    $kategori  = trim($_POST['kategori_tahap'] ?? 'Diperiksa');
    if (!in_array($kategori, $kategoriOpsi, true)) $kategori = 'Diperiksa';
    $catatan   = trim($_POST['catatan_perkembangan'] ?? '');
    $statusBaru = $_POST['status_terkini'] ?? '';
    if ($statusBaru !== '' && !in_array($statusBaru, sk_status_options($skRow['status'] ?? null), true)) $statusBaru = '';

    if ($skId <= 0 || $catatan === '') {
        $error = 'Pilih surat internal dan tuliskan catatan perkembangan keterangan.';
    } else {
        try {
            $pdo->beginTransaction();

            $chkSk = $pdo->prepare("SELECT id, status, nomor_agenda, unit_pengolah_id FROM surat_keluar WHERE id = ? FOR UPDATE");
            $chkSk->execute([$skId]);
            $skRow = $chkSk->fetch();

            if (!$skRow) {
                throw new RuntimeException('Surat internal tidak ditemukan.');
            }
            if ($isOperatorUnit && (int)$skRow['unit_pengolah_id'] !== user_unit_id()) {
                throw new RuntimeException('Anda tidak berwenang memperbarui riwayat surat internal milik unit lain.');
            }
            if ($isOperatorUnit) {
                $statusBaru = '';
            }

            // Gabungkan kategori tahap dengan catatan
            $fullKeterangan = '[' . $kategori . '] ' . $catatan;

            // 1. Simpan ke tabel riwayat kronologis tanpa menimpa yang lama
            $stKh = $pdo->prepare("
                INSERT INTO surat_keluar_keterangan_histories (
                    surat_keluar_id, keterangan, created_by, created_at
                ) VALUES (?, ?, ?, NOW())
            ");
            $stKh->execute([$skId, $fullKeterangan, $_SESSION['user']['id']]);
            $newKhId = (int)$pdo->lastInsertId();

            // 2. Perbarui kolom keterangan terakhir dan status (jika diubah) pada surat_keluar
            $sqlUp = "UPDATE surat_keluar SET keterangan = ?";
            $paramsUp = [$catatan];
            if ($statusBaru !== '' && $statusBaru !== $skRow['status']) {
                $sqlUp .= ", status = ?";
                $paramsUp[] = $statusBaru;

                // Catat status history
                $h = $pdo->prepare("INSERT INTO surat_keluar_status_histories (surat_keluar_id, status_lama, status_baru, keterangan, changed_by) VALUES (?, ?, ?, ?, ?)");
                $h->execute([$skId, $skRow['status'], $statusBaru, $fullKeterangan, $_SESSION['user']['id']]);
            }
            $sqlUp .= " WHERE id = ?";
            $paramsUp[] = $skId;

            $pdo->prepare($sqlUp)->execute($paramsUp);

            audit_log($pdo, 'ADD_KETERANGAN_HISTORY', 'surat_keluar', $skId, [
                'nomor_agenda' => $skRow['nomor_agenda'],
                'tahap' => $kategori,
                'keterangan' => $catatan
            ]);

            // Status naskah DISPOSISI -> nomor disposisi dibuat otomatis (bila belum ada)
            $noDisp = ensure_nomor_disposisi_sk($pdo, $skId);

            $pdo->commit();
            redirect_with('surat_keluar_riwayat.php?id=' . $skId, 'ok', 'Catatan perkembangan surat berhasil disimpan dalam riwayat kronologis.' . ($noDisp ? ' No. Disposisi: ' . $noDisp : ''));
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $error = 'Gagal menyimpan riwayat keterangan: ' . $e->getMessage();
        }
    }
}

// Ambil daftar surat keluar untuk dropdown
if ($isOperatorUnit) {
    $stSkList = $pdo->prepare("
        SELECT sk.id, sk.nomor_agenda, sk.nomor_nota_dinas, sk.perihal, up.unit_name, up.unit_code
        FROM surat_keluar sk
        LEFT JOIN units up ON up.id = sk.unit_pengolah_id
        WHERE sk.unit_pengolah_id = ?
        ORDER BY sk.created_at DESC, sk.id DESC
        LIMIT 250
    ");
    $stSkList->execute([user_unit_id()]);
    $daftarSuratKeluar = $stSkList->fetchAll();
} else {
    $daftarSuratKeluar = $pdo->query("
        SELECT sk.id, sk.nomor_agenda, sk.nomor_nota_dinas, sk.perihal, up.unit_name, up.unit_code
        FROM surat_keluar sk
        LEFT JOIN units up ON up.id = sk.unit_pengolah_id
        ORDER BY sk.created_at DESC, sk.id DESC
        LIMIT 250
    ")->fetchAll();
}

// Ambil seluruh riwayat keterangan untuk surat yang dipilih (Urutan kronologis dari paling awal 1, 2, 3...)
$historiesList = [];
if ($selectedSkId > 0) {
    $stHist = $pdo->prepare("
        SELECT kh.*, u.name AS nama_petugas
        FROM surat_keluar_keterangan_histories kh
        JOIN users u ON u.id = kh.created_by
        WHERE kh.surat_keluar_id = ?
        ORDER BY kh.created_at ASC, kh.id ASC
    ");
    $stHist->execute([$selectedSkId]);
    $historiesList = $stHist->fetchAll();
}

require __DIR__ . '/includes/page_top.php';
?>

<div style="display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:12px;margin-bottom:14px">
    <div>
        <h1 style="margin:0 0 4px;font-size:22px">Riwayat Keterangan Surat Internal</h1>
        <p style="margin:0;color:#64748b;font-size:13px">
            Catatan perjalanan naskah surat dari waktu ke waktu. Setiap pembaruan tersimpan sebagai linimasa utuh tanpa menghapus catatan sebelumnya.
        </p>
    </div>
    <div>
        <a href="surat_keluar.php" class="btn" style="background:#fff;border:1px solid #cbd5e1;color:#334155">
            📋 Daftar Surat Internal
        </a>
    </div>
</div>

<?php if ($notice): ?><div class="notice"><?=e($notice)?></div><?php endif; ?>
<?php if ($error): ?><div class="notice err"><?=e($error)?></div><?php endif; ?>

<!-- 1. PILIH SURAT INTERNAL -->
<section class="panel pad" style="margin-bottom:20px">
    <label style="font-weight:700;font-size:14px;color:#0f172a;display:block;margin-bottom:8px">
        Pilih Surat Internal untuk Melihat & Menambah Riwayat:
    </label>
    <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
        <select style="flex:1;min-width:320px;padding:10px;border-radius:7px;border:1px solid #cbd5e1;font-size:13px" onchange="if(this.value) window.location.href='surat_keluar_riwayat.php?id='+this.value">
            <option value="">-- Pilih Surat Internal berdasarkan Nomor Agenda / Nota Dinas --</option>
            <?php foreach ($daftarSuratKeluar as $skItem): ?>
                <option value="<?=$skItem['id']?>" <?=($selectedSkId === (int)$skItem['id']) ? 'selected' : ''?>>
                    <?=e($skItem['nomor_agenda'] . ' — ' . $skItem['unit_name'] . ' (ND: ' . $skItem['nomor_nota_dinas'] . ') — ' . mb_strimwidth($skItem['perihal'], 0, 45, '...'))?>
                </option>
            <?php endforeach; ?>
        </select>
        <?php if ($selectedSkId > 0): ?>
            <a href="surat_keluar_riwayat.php" class="btn" style="background:#f1f5f9;border:1px solid #cbd5e1;color:#475569">
                Reset Pilihan
            </a>
        <?php endif; ?>
    </div>
</section>

<!-- 2. DATA SURAT KELUAR TERPILIH -->
<?php if ($selectedSurat): ?>
<div style="background:#fff;border:1px solid #bbf7d0;border-left:5px solid #16a34a;border-radius:9px;padding:18px 22px;margin-bottom:22px;box-shadow:0 1px 4px rgba(0,0,0,0.04)">
    <div style="display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:10px;margin-bottom:12px">
        <div>
            <span style="font-family:monospace;font-size:14px;font-weight:700;background:#dcfce7;color:#166534;padding:3px 8px;border-radius:4px">
                <?=e($selectedSurat['nomor_agenda'])?>
            </span>
            <span class="status blue" style="margin-left:8px"><?=e(status_text($selectedSurat['status']))?></span>
            <?php if ($selectedSurat['status'] === 'DISPOSISI' && !empty($selectedSurat['nomor_disposisi'])): ?>
                <span style="font-family:monospace;font-size:13px;font-weight:700;background:#ede9fe;color:#5b21b6;padding:3px 8px;border-radius:4px;margin-left:8px">
                    No. Disposisi: <?=e($selectedSurat['nomor_disposisi'])?>
                </span>
            <?php endif; ?>
            <h3 style="margin:8px 0 4px;font-size:16px;color:#0f172a"><?=e($selectedSurat['perihal'])?></h3>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap">
            <?php if ($selectedSurat['status'] === 'DISPOSISI' && !empty($selectedSurat['nomor_disposisi'])): ?>
                <a href="cetak_disposisi_internal.php?id=<?=$selectedSurat['id']?>" target="_blank" class="btn small" style="background:#7c3aed;color:#fff">
                    🖨️ Cetak Lembar Disposisi
                </a>
            <?php endif; ?>
            <a href="surat_keluar_edit.php?id=<?=$selectedSurat['id']?>" class="btn small" style="background:#0284c7;color:#fff">
                ✏️ Edit Surat
            </a>
        </div>
    </div>

    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:12px;background:#f8fafc;padding:12px 16px;border-radius:6px;border:1px solid #e2e8f0;font-size:13px">
        <div>
            <span class="muted" style="display:block;font-size:11px">Direktorat Pengirim (Surat Dari):</span>
            <b style="color:#0f172a"><?=e($selectedSurat['nama_unit_pengolah'])?> (<?=e($selectedSurat['kode_unit_pengolah'])?>)</b>
        </div>
        <div>
            <span class="muted" style="display:block;font-size:11px">Nomor & Tanggal Nota Dinas:</span>
            <b><?=e($selectedSurat['nomor_nota_dinas'] ?? '-')?></b> (<?=date('d/m/Y', strtotime($selectedSurat['tanggal_nota_dinas'] ?: date('Y-m-d')))?>)
        </div>
        <div>
            <span class="muted" style="display:block;font-size:11px">Tujuan / Penerima:</span>
            <b><?=e($selectedSurat['tujuan_nama'])?></b>
        </div>
        <div>
            <span class="muted" style="display:block;font-size:11px">Dokumen Terlampir:</span>
            <?php if ($selectedSurat['file_id']): ?>
                <a href="file_download.php?type=SURAT_KELUAR&id=<?=$selectedSurat['file_id']?>" target="_blank" style="color:#2563eb;font-weight:600">
                    📄 <?=e(mb_strimwidth($selectedSurat['file_name'] ?? 'Dokumen', 0, 18, '...'))?>
                </a>
            <?php else: ?>
                <span class="muted">Belum ada file</span>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- 3. FORM INPUT CATATAN PERKEMBANGAN BARU -->
<?php if ($canManage): ?>
<section class="panel pad" style="margin-bottom:22px">
    <h2 style="margin-top:0;font-size:16px">+ Tambah Catatan Perkembangan Surat Internal</h2>
    <p class="muted" style="font-size:13px;margin:0 0 14px">
        Setiap keterangan baru yang Anda tulis akan ditambahkan ke linimasa di bawah ini tanpa menghapus catatan sebelumnya.
    </p>

    <form method="post">
        <input type="hidden" name="csrf_token" value="<?=e(csrf_token())?>">
        <input type="hidden" name="surat_keluar_id" value="<?=$selectedSurat['id']?>">

        <div class="form-grid">
            <label>Tahap / Kategori Catatan
                <select name="kategori_tahap">
                    <option value="Diperiksa">Diperiksa</option>
                    <option value="Selesai">Selesai</option>
                    <option value="Dikembalikan">Dikembalikan</option>
                </select>
            </label>

            <label>Perbarui Status Surat (Opsional)
                <select name="status_terkini">
                    <option value="">-- Pertahankan Status Saat Ini (<?=e(status_text($selectedSurat['status']))?>) --</option>
                    <?php foreach (sk_status_options($selectedSurat['status']) as $st): ?>
                        <option value="<?=$st?>"><?=e(status_text($st))?></option>
                    <?php endforeach; ?>
                </select>
            </label>

            <label class="wide">Catatan Perkembangan Surat *
                <textarea name="catatan_perkembangan" rows="3" required placeholder="Contoh: Dokumen telah diperiksa dan diteruskan kepada bagian terkait / Menunggu kelengkapan dokumen pendukung..."></textarea>
            </label>
        </div>

        <p style="margin-top:14px">
            <button type="submit" class="btn primary" style="padding:10px 20px">
                💾 Simpan Catatan Perkembangan
            </button>
        </p>
    </form>
</section>
<?php endif; ?>

<!-- 4. TAMPILAN LINIMASA RIWAYAT KETERANGAN SURAT (SESUAI CONTOH PENGGUNA) -->
<section class="panel pad">
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px;border-bottom:1px solid #e2e8f0;padding-bottom:12px">
        <div>
            <h2 style="margin:0 0 2px;font-size:17px">Linimasa Riwayat Surat Internal</h2>
            <div style="font-size:12px;color:#64748b">
                Nomor Agenda: <b><?=e($selectedSurat['nomor_agenda'])?></b> · Direktorat: <b><?=e($selectedSurat['nama_unit_pengolah'])?></b>
            </div>
        </div>
        <span class="muted" style="font-size:12px">
            Total Riwayat: <b><?=count($historiesList)?></b> catatan
        </span>
    </div>

    <?php if (empty($historiesList)): ?>
        <p class="muted" style="text-align:center;padding:24px 0">Belum ada riwayat perkembangan tercatat untuk surat ini.</p>
    <?php else: ?>
        <div style="display:flex;flex-direction:column;gap:16px">
            <?php foreach ($historiesList as $idx => $h): ?>
                <div style="background:#fff;border:1px solid #cbd5e1;border-left:4px solid #16a34a;border-radius:8px;padding:16px;box-shadow:0 1px 3px rgba(0,0,0,0.03);position:relative">
                    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:6px">
                        <b style="font-size:13px;color:#0f172a">
                            <?=$idx + 1?>. <?=date('d F Y – H:i', strtotime($h['created_at']))?>
                        </b>
                        <span style="font-size:11px;color:#64748b;background:#f1f5f9;padding:3px 8px;border-radius:4px;border:1px solid #e2e8f0">
                            👤 Petugas: <b><?=e($h['nama_petugas'])?></b>
                        </span>
                    </div>

                    <div style="font-size:13px;color:#1e293b;line-height:1.5;white-space:pre-wrap;background:#f8fafc;padding:10px 14px;border-radius:6px;border:1px solid #f1f5f9;margin-top:6px">
                        <?=e($h['keterangan'])?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>

<?php else: ?>
    <!-- JIKA BELUM MEMILIH SURAT INTERNAL -->
    <div style="background:#fff;border:1px solid #cbd5e1;border-radius:8px;padding:36px;text-align:center;color:#64748b">
        <span style="font-size:32px;display:block;margin-bottom:8px">💬</span>
        <h3 style="margin:0 0 6px;color:#0f172a">Pilih Surat Internal</h3>
        <p style="margin:0 0 16px;font-size:13px">Silakan pilih surat internal pada dropdown di atas atau klik tombol <b>Riwayat</b> pada halaman Daftar Surat Internal.</p>
        <a href="surat_keluar.php" class="btn primary">Buka Daftar Surat Internal</a>
    </div>
<?php endif; ?>

<?php require __DIR__ . '/includes/page_bottom.php'; ?>

