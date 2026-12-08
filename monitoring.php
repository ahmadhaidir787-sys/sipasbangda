<?php
declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';
require_login();
require_role_any(['SUPER_ADMIN', 'ADMIN_PERSURATAN']);

$title = 'Daftar Monitoring Surat';
$active = 'monitoring';
$active_sub = 'daftar';
$notice = flash_message('ok');
$error = '';

$currentTab = $_GET['tab'] ?? 'sm';
if (!in_array($currentTab, ['sm', 'sk'], true)) {
    $currentTab = 'sm';
}

// Parameter pencarian & filter (berlaku untuk tab SM maupun SK)
$q = trim((string)($_GET['q'] ?? ''));
$filterStatus = trim((string)($_GET['status'] ?? ''));
$filterUnit = (int)($_GET['unit_id'] ?? 0);

// =============================================================================
// MONITORING = HALAMAN PEMANTAUAN (READ ONLY)
// Perubahan data dilakukan melalui menu Penginputan (Surat Masuk / Surat Keluar).
// Request POST ditolak di sisi server agar tidak dapat ditembus tanpa tombol.
// =============================================================================
if ($_SERVER['REQUEST_METHOD'] !== 'GET' && $_SERVER['REQUEST_METHOD'] !== 'HEAD') {
    http_response_code(403);
    exit('Halaman Monitoring bersifat baca saja. Perubahan data dilakukan melalui menu Penginputan.');
}

// =============================================================================
// QUERY DATA MASTER FILTER (UNIT & STATUS)
// =============================================================================
$unitsList = $pdo->query("SELECT id, unit_name, unit_code FROM units ORDER BY unit_name ASC")->fetchAll();

// Daftar opsi status yang umum dipakai (disesuaikan dengan nilai status di database)
$statusOptionsSm = [
    'BARU',
    'DIPROSES',
    'MENUNGGU_TINDAK_LANJUT',
    'SELESAI',
    'DITUTUP',
    'DIBATALKAN',
];

$statusOptionsSk = [
    'DRAFT',
    'PROSES',
    'DIKIRIM',
    'DIARSIPKAN',
    'DIBATALKAN',
];

// =============================================================================
// QUERY DATA MONITORING (MURNI MEMBACA DATA DARI MODUL-MODUL EKSISTING)
// =============================================================================

// 1. Data Penugasan Disposisi Surat Masuk (dengan pencarian multi-kolom & filter)
$sqlSm = "
    SELECT 
        dt.id AS target_id,
        dt.status AS status_target,
        dt.batas_waktu,
        dt.catatan AS catatan_target,
        u.unit_name,
        u.unit_code,
        sm.id AS sm_id,
        sm.nomor_agenda,
        sm.nomor_surat,
        sm.perihal,
        d.tingkat_pemberi_arahan,
        d.nama_pemberi_arahan,
        (SELECT COUNT(*) FROM monitoring_updates mu WHERE mu.disposisi_tujuan_id = dt.id) AS count_updates,
        (SELECT mu.tanggal_informasi FROM monitoring_updates mu WHERE mu.disposisi_tujuan_id = dt.id ORDER BY mu.id DESC LIMIT 1) AS last_update_waktu
    FROM disposisi_tujuan dt
    JOIN disposisi d ON d.id = dt.disposisi_id
    JOIN surat_masuk sm ON sm.id = d.surat_masuk_id
    JOIN units u ON u.id = dt.unit_id
    WHERE 1=1
";
$paramsSm = [];

if ($q !== '') {
    $sqlSm .= " AND (
        sm.nomor_agenda LIKE :q1
        OR sm.nomor_surat LIKE :q2
        OR sm.perihal LIKE :q3
        OR u.unit_name LIKE :q4
        OR u.unit_code LIKE :q5
        OR d.tingkat_pemberi_arahan LIKE :q6
        OR d.nama_pemberi_arahan LIKE :q7
        OR dt.catatan LIKE :q8
    )";
    $likeSm = '%' . $q . '%';
    for ($i = 1; $i <= 8; $i++) {
        $paramsSm[":q{$i}"] = $likeSm;
    }
}

if ($currentTab === 'sm' && $filterStatus !== '') {
    $sqlSm .= " AND dt.status = :status_sm";
    $paramsSm[':status_sm'] = $filterStatus;
}

if ($filterUnit > 0) {
    $sqlSm .= " AND dt.unit_id = :unit_sm";
    $paramsSm[':unit_sm'] = $filterUnit;
}

$sqlSm .= "
    ORDER BY (dt.status IN ('SELESAI', 'DITUTUP', 'DIBATALKAN')), (dt.batas_waktu IS NULL), dt.batas_waktu ASC, dt.id DESC
    LIMIT 200
";
$stTargets = $pdo->prepare($sqlSm);
$stTargets->execute($paramsSm);
$smTargets = $stTargets->fetchAll();

// 2. Data Monitoring Surat Keluar (dengan pencarian multi-kolom & filter)
$sqlSk = "
    SELECT 
        sk.*,
        up.unit_name AS nama_direktorat,
        up.unit_code AS kode_direktorat,
        (SELECT COUNT(*) FROM surat_keluar_keterangan_histories kh WHERE kh.surat_keluar_id = sk.id) AS count_histories,
        (SELECT kh.created_at FROM surat_keluar_keterangan_histories kh WHERE kh.surat_keluar_id = sk.id ORDER BY kh.id DESC LIMIT 1) AS last_update_waktu
    FROM surat_keluar sk
    LEFT JOIN units up ON up.id = sk.unit_pengolah_id
    WHERE 1=1
";
$paramsSk = [];

if ($q !== '') {
    $sqlSk .= " AND (
        sk.nomor_agenda LIKE :q1
        OR sk.nomor_nota_dinas LIKE :q2
        OR sk.perihal LIKE :q3
        OR sk.keterangan LIKE :q4
        OR up.unit_name LIKE :q5
        OR up.unit_code LIKE :q6
    )";
    $likeSk = '%' . $q . '%';
    for ($i = 1; $i <= 6; $i++) {
        $paramsSk[":q{$i}"] = $likeSk;
    }
}

if ($currentTab === 'sk' && $filterStatus !== '') {
    $sqlSk .= " AND sk.status = :status_sk";
    $paramsSk[':status_sk'] = $filterStatus;
}

if ($filterUnit > 0) {
    $sqlSk .= " AND sk.unit_pengolah_id = :unit_sk";
    $paramsSk[':unit_sk'] = $filterUnit;
}

$sqlSk .= "
    ORDER BY (sk.status IN ('DIKIRIM', 'DIARSIPKAN')), sk.created_at DESC
    LIMIT 200
";
$stSk = $pdo->prepare($sqlSk);
$stSk->execute($paramsSk);
$skList = $stSk->fetchAll();

// Helper untuk membangun URL tab sambil mempertahankan filter aktif
$buildTabUrl = static function (string $tabName) use ($q, $filterUnit): string {
    $query = ['tab' => $tabName];
    if ($q !== '') {
        $query['q'] = $q;
    }
    if ($filterUnit > 0) {
        $query['unit_id'] = $filterUnit;
    }
    return 'monitoring.php?' . http_build_query($query);
};

$activeStatusOptions = ($currentTab === 'sk') ? $statusOptionsSk : $statusOptionsSm;

require __DIR__ . '/includes/page_top.php';
?>

<div style="display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:12px;margin-bottom:14px">
    <div>
        <h1 style="margin:0 0 4px;font-size:22px">Daftar Monitoring Surat</h1>
        <p style="margin:0;color:#64748b;font-size:13px">
            Halaman pemantauan (baca saja) atas data dan pembaruan yang dicatat melalui menu Penginputan. Pegawai direktorat dapat melihat perkembangan melalui halaman publik tanpa login.
        </p>
    </div>
    <div style="display:flex;gap:8px">
        <a href="tracking.php" target="_blank" class="btn" style="background:#0284c7;color:#fff;font-size:12px">
            🔍 Buka Halaman Publik Pelacakan ↗
        </a>
        <a href="monitoring_riwayat.php" class="btn" style="background:#fff;border:1px solid #cbd5e1;color:#334155;font-size:12px">
            📈 Riwayat Perkembangan
        </a>
    </div>
</div>

<?php if ($notice): ?><div class="notice"><?=e($notice)?></div><?php endif; ?>
<?php if ($error): ?><div class="notice err"><?=e($error)?></div><?php endif; ?>

<!-- BANNER INFORMASI KONSEP MONITORING -->
<div style="background:#f0fdf4;border:1px solid #bbf7d0;border-radius:8px;padding:14px 18px;margin-bottom:20px;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px">
    <div style="font-size:13px;color:#166534">
        <b>📌 Prinsip Monitoring SIPAS-BANGDA:</b>
        <div style="margin-top:3px;color:#15803d;font-size:12px">
            Monitoring bersifat baca saja. Perubahan data dilakukan melalui menu Penginputan (Surat Masuk, Disposisi, dan Surat Keluar). Pegawai direktorat cukup menggunakan tautan pelacakan publik.
        </div>
    </div>
    <div>
        <span style="font-size:11px;background:#dcfce7;color:#166534;padding:4px 10px;border-radius:6px;font-weight:700;border:1px solid #86efac">
            Read Only
        </span>
    </div>
</div>

<!-- FORM PENCARIAN & FILTER -->
<section class="panel pad" style="margin-bottom:16px">
    <form method="GET" action="monitoring.php" style="display:flex;flex-wrap:wrap;gap:10px;align-items:flex-end">
        <input type="hidden" name="tab" value="<?=e($currentTab)?>">

        <div style="flex:2 1 260px">
            <label for="q" style="display:block;font-size:12px;font-weight:600;color:#334155;margin-bottom:4px">
                Pencarian (No. Agenda, No. Surat / ND, Perihal, Unit/Arahan)
            </label>
            <input
                id="q"
                type="text"
                name="q"
                value="<?=e($q)?>"
                placeholder="Ketik kata kunci..."
                style="width:100%;padding:8px 10px;border:1px solid #cbd5e1;border-radius:6px;font-size:13px"
            >
        </div>

        <div style="flex:1 1 180px">
            <label for="status" style="display:block;font-size:12px;font-weight:600;color:#334155;margin-bottom:4px">
                Status <?= $currentTab === 'sk' ? 'Surat Keluar' : 'Disposisi' ?>
            </label>
            <select
                id="status"
                name="status"
                style="width:100%;padding:8px 10px;border:1px solid #cbd5e1;border-radius:6px;font-size:13px;background:#fff"
            >
                <option value="">Semua Status</option>
                <?php foreach ($activeStatusOptions as $stOpt): ?>
                    <option value="<?=e($stOpt)?>" <?=$filterStatus === $stOpt ? 'selected' : ''?>>
                        <?=e(status_text($stOpt))?> (<?=e($stOpt)?>)
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div style="flex:1 1 210px">
            <label for="unit_id" style="display:block;font-size:12px;font-weight:600;color:#334155;margin-bottom:4px">
                Unit Tujuan / Pengolah
            </label>
            <select
                id="unit_id"
                name="unit_id"
                style="width:100%;padding:8px 10px;border:1px solid #cbd5e1;border-radius:6px;font-size:13px;background:#fff"
            >
                <option value="0">Semua Unit</option>
                <?php foreach ($unitsList as $uOpt): ?>
                    <option value="<?=(int)$uOpt['id']?>" <?=$filterUnit === (int)$uOpt['id'] ? 'selected' : ''?>>
                        <?=e($uOpt['unit_name'])?><?= !empty($uOpt['unit_code']) ? ' (' . e($uOpt['unit_code']) . ')' : '' ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div style="display:flex;gap:8px">
            <button type="submit" class="btn" style="background:#2563eb;color:#fff;padding:8px 14px;font-size:13px">
                Terapkan Filter
            </button>
            <a href="monitoring.php?tab=<?=urlencode($currentTab)?>" class="btn" style="background:#f1f5f9;border:1px solid #cbd5e1;color:#334155;padding:8px 12px;font-size:13px">
                Reset
            </a>
        </div>
    </form>
</section>

<!-- TAB SWITCHER: SURAT MASUK & DISPOSISI VS SURAT KELUAR -->
<div style="display:flex;gap:8px;border-bottom:2px solid #e2e8f0;margin-bottom:20px">
    <a href="<?=e($buildTabUrl('sm'))?>" class="btn" style="border-radius:6px 6px 0 0;text-decoration:none;font-weight:600;font-size:13px;border-bottom:none;<?=$currentTab==='sm' ? 'background:#2563eb;color:#fff;' : 'background:#f8fafc;color:#64748b;border:1px solid #cbd5e1;border-bottom:none;'?>">
        ✉️ Monitoring Surat Masuk & Disposisi Unit (<?=count($smTargets)?>)
    </a>
    <a href="<?=e($buildTabUrl('sk'))?>" class="btn" style="border-radius:6px 6px 0 0;text-decoration:none;font-weight:600;font-size:13px;border-bottom:none;<?=$currentTab==='sk' ? 'background:#2563eb;color:#fff;' : 'background:#f8fafc;color:#64748b;border:1px solid #cbd5e1;border-bottom:none;'?>">
        ➤ Monitoring Surat Keluar & Nota Dinas (<?=count($skList)?>)
    </a>
</div>

<!-- ========================================================================= -->
<!-- TAB 1: MONITORING SURAT MASUK & DISPOSISI UNIT                             -->
<!-- ========================================================================= -->
<?php if ($currentTab === 'sm'): ?>

    <!-- DAFTAR MONITORING SURAT MASUK -->
    <section class="panel pad">
        <h2 style="margin:0 0 12px;font-size:16px">Daftar Status Penugasan Disposisi Unit</h2>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th style="width:45px;text-align:center">No.</th>
                        <th>Nomor Agenda</th>
                        <th>Perihal Surat</th>
                        <th>Unit Tujuan</th>
                        <th>Tenggat</th>
                        <th>Status Saat Ini</th>
                        <th>Catatan Perkembangan Terakhir</th>
                        <th style="text-align:center">Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($smTargets)): ?>
                        <tr><td colspan="8" class="empty">Tidak ada penugasan disposisi yang sesuai dengan pencarian/filter.</td></tr>
                    <?php else: foreach ($smTargets as $idx => $t): 
                        $isLate = ($t['batas_waktu'] && $t['batas_waktu'] < date('Y-m-d') && !in_array($t['status_target'], ['SELESAI', 'DITUTUP', 'DIBATALKAN'], true));
                    ?>
                        <tr style="<?=$isLate ? 'background:#fffafa' : ''?>">
                            <td style="text-align:center;color:#64748b"><?=$idx + 1?></td>
                            <td>
                                <span style="font-family:monospace;font-size:13px;font-weight:700;color:#1e3a8a">
                                    <?=e($t['nomor_agenda'])?>
                                </span>
                                <small style="display:block;color:#64748b"><?=e($t['nomor_surat'])?></small>
                            </td>
                            <td>
                                <div style="font-size:13px;color:#1e293b;line-height:1.4"><?=e($t['perihal'])?></div>
                            </td>
                            <td>
                                <b style="color:#0f172a"><?=e($t['unit_name'])?></b>
                                <small style="display:block;color:#64748b">Arahan: <?=e($t['tingkat_pemberi_arahan'])?></small>
                            </td>
                            <td style="white-space:nowrap">
                                <?php if ($t['batas_waktu']): ?>
                                    <span style="color:<?=$isLate ? '#b91c1c;font-weight:700' : '#475569'?>">
                                        <?=date('d/m/Y', strtotime($t['batas_waktu']))?>
                                    </span>
                                    <?php if ($isLate): ?><small style="display:block;color:#b91c1c;font-weight:700">Terlambat</small><?php endif; ?>
                                <?php else: ?>
                                    <span class="muted">-</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <span class="status <?=$isLate ? 'red' : 'blue'?>">
                                    <?=e(status_text($t['status_target']))?>
                                </span>
                            </td>
                            <td>
                                <div style="font-size:12px;color:#334155;line-height:1.4">
                                    <?= $t['catatan_target'] ? e(mb_strimwidth($t['catatan_target'], 0, 70, '...')) : '<span class="muted">-</span>' ?>
                                </div>
                            </td>
                            <td style="text-align:center;white-space:nowrap">
                                <a href="monitoring_riwayat.php?jenis=sm&q=<?=urlencode($t['nomor_agenda'])?>" class="btn small" style="background:#16a34a;color:#fff" title="Lihat riwayat tindak lanjut (baca saja)">
                                    💬 Riwayat (<?=$t['count_updates']?>)
                                </a>
                                <a href="tracking.php?q=<?=urlencode($t['nomor_agenda'])?>" target="_blank" class="btn small" style="background:#f1f5f9;border:1px solid #cbd5e1;color:#1e293b" title="Pratinjau tampilan publik">
                                    👁️ Publik
                                </a>
                            </td>
                        </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </section>

<!-- ========================================================================= -->
<!-- TAB 2: MONITORING SURAT KELUAR & NOTA DINAS                                -->
<!-- ========================================================================= -->
<?php elseif ($currentTab === 'sk'): ?>

    <!-- DAFTAR MONITORING SURAT KELUAR -->
    <section class="panel pad">
        <h2 style="margin:0 0 12px;font-size:16px">Daftar Status Surat Keluar & Nota Dinas</h2>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th style="width:45px;text-align:center">No.</th>
                        <th>Nomor Agenda</th>
                        <th>Direktorat Pengirim</th>
                        <th>Nomor & Tanggal ND</th>
                        <th>Perihal</th>
                        <th>Status</th>
                        <th>Keterangan Terakhir</th>
                        <th style="text-align:center">Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($skList)): ?>
                        <tr><td colspan="8" class="empty">Tidak ada surat keluar yang sesuai dengan pencarian/filter.</td></tr>
                    <?php else: foreach ($skList as $idx => $skItem): ?>
                        <tr>
                            <td style="text-align:center;color:#64748b"><?=$idx + 1?></td>
                            <td>
                                <span style="font-family:monospace;font-size:13px;font-weight:700;color:#1e3a8a">
                                    <?=e($skItem['nomor_agenda'])?>
                                </span>
                            </td>
                            <td>
                                <b style="color:#0f172a"><?=e($skItem['nama_direktorat'])?></b>
                            </td>
                            <td>
                                <span style="font-weight:600;color:#166534">📋 <?=e($skItem['nomor_nota_dinas'])?></span>
                                <small style="display:block;color:#64748b"><?=date('d/m/Y', strtotime($skItem['tanggal_nota_dinas'] ?: date('Y-m-d')))?></small>
                            </td>
                            <td>
                                <div style="font-size:13px;color:#1e293b;line-height:1.4"><?=e($skItem['perihal'])?></div>
                            </td>
                            <td>
                                <span class="status blue"><?=e(status_text($skItem['status']))?></span>
                            </td>
                            <td>
                                <div style="font-size:12px;color:#334155;line-height:1.4">
                                    <?= $skItem['keterangan'] ? e(mb_strimwidth($skItem['keterangan'], 0, 70, '...')) : '<span class="muted">-</span>' ?>
                                </div>
                            </td>
                            <td style="text-align:center;white-space:nowrap">
                                <a href="monitoring_riwayat.php?jenis=sk&q=<?=urlencode($skItem['nomor_agenda'])?>" class="btn small" style="background:#16a34a;color:#fff" title="Lihat riwayat perubahan (baca saja)">
                                    💬 Riwayat (<?=$skItem['count_histories']?>)
                                </a>
                                <a href="tracking.php?q=<?=urlencode($skItem['nomor_agenda'])?>" target="_blank" class="btn small" style="background:#f1f5f9;border:1px solid #cbd5e1;color:#1e293b" title="Pratinjau tampilan publik">
                                    👁️ Publik
                                </a>
                            </td>
                        </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </section>

<?php endif; ?>

<?php require __DIR__ . '/includes/page_bottom.php'; ?>