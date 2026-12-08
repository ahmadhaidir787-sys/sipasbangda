<?php
declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';
require_login();
require_role_any(['SUPER_ADMIN', 'ADMIN_PERSURATAN']);

$title = 'Laporan & Rekapitulasi';
$active = 'laporan';
$notice = flash_message('ok');
$error = '';

// Parameter filter
$tab = $_GET['tab'] ?? 'ringkasan';
$allowedTabs = ['ringkasan', 'surat_masuk', 'surat_keluar', 'disposisi', 'kinerja_unit'];
if (!in_array($tab, $allowedTabs, true)) {
    $tab = 'ringkasan';
}

$startDate = $_GET['start_date'] ?? date('Y-m-01');
$endDate   = $_GET['end_date'] ?? date('Y-m-d');
$filterStatus = trim($_GET['status'] ?? '');
$filterSifat  = trim($_GET['sifat'] ?? '');
$filterUnitId = (int)($_GET['unit_id'] ?? 0);
$searchQ      = trim($_GET['q'] ?? '');

$startDateTime = $startDate . ' 00:00:00';
$endDateTime   = $endDate . ' 23:59:59';

// Ambil master data untuk filter
$units = $pdo->query("SELECT id, unit_name, level_unit FROM units WHERE is_active = 1 ORDER BY level_unit, unit_name")->fetchAll();
$klasifikasiList = $pdo->query("SELECT id, kode, uraian FROM klasifikasi_surat WHERE is_active = 1 ORDER BY kode")->fetchAll();

// =============================================================================
// LOGIKA EKSPOR CSV
// =============================================================================
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    $filename = sprintf('Laporan_%s_%s_sd_%s.csv', strtoupper($tab), $startDate, $endDate);
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Pragma: no-cache');
    header('Expires: 0');

    $out = fopen('php://output', 'w');
    // Tulis UTF-8 BOM agar terbaca sempurna di Microsoft Excel
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));

    // Judul & KOP Resmi
    fputcsv($out, ['KEMENTERIAN DALAM NEGERI REPUBLIK INDONESIA'], ';');
    fputcsv($out, ['DIREKTORAT JENDERAL BINA PEMBANGUNAN DAERAH'], ';');
    fputcsv($out, ['UNIT LAYANAN ADMINISTRASI (ULA)'], ';');
    $tabTitle = match($tab) {
        'surat_masuk' => 'REKAP SURAT EKSTERNAL',
        'surat_keluar' => 'REKAP SURAT INTERNAL',
        'disposisi' => 'REKAPITULASI DISPOSISI',
        'kinerja_unit' => 'KINERJA KEPATUHAN UNIT',
        default => 'RINGKASAN EKSEKUTIF'
    };
    fputcsv($out, ['LAPORAN: ' . $tabTitle], ';');
    fputcsv($out, ['Periode: ' . date('d/m/Y', strtotime($startDate)) . ' s/d ' . date('d/m/Y', strtotime($endDate))], ';');
    fputcsv($out, ['Dicetak Oleh: ' . ($_SESSION['user']['name'] ?? 'Petugas ULA') . ' pada ' . date('d/m/Y H:i:s')], ';');
    fputcsv($out, [], ';');

    if ($tab === 'surat_masuk') {
        fputcsv($out, ['No', 'Nomor Agenda', 'Nomor Surat', 'Tanggal Surat', 'Tanggal Terima', 'Asal Surat', 'Unit Pengirim', 'Perihal', 'Sifat', 'Media', 'Status'], ';');
        $sqlSM = "
            SELECT sm.*, u.unit_name AS asal_unit 
            FROM surat_masuk sm 
            LEFT JOIN units u ON u.id = sm.asal_unit_id 
            WHERE sm.tanggal_terima >= ? AND sm.tanggal_terima <= ?
        ";
        $p = [$startDateTime, $endDateTime];
        if ($filterStatus !== '') { $sqlSM .= " AND sm.status = ?"; $p[] = $filterStatus; }
        if ($filterSifat !== '') { $sqlSM .= " AND sm.sifat_surat = ?"; $p[] = $filterSifat; }
        if ($searchQ !== '') { $sqlSM .= " AND (sm.nomor_agenda LIKE ? OR sm.nomor_surat LIKE ? OR sm.perihal LIKE ? OR sm.asal_nama LIKE ?)"; $lk = "%$searchQ%"; $p = array_merge($p, [$lk, $lk, $lk, $lk]); }
        $sqlSM .= " ORDER BY sm.tanggal_terima DESC, sm.id DESC";

        $st = $pdo->prepare($sqlSM);
        $st->execute($p);
        $no = 1;
        while ($r = $st->fetch()) {
            fputcsv($out, [
                $no++,
                $r['nomor_agenda'],
                $r['nomor_surat'],
                date('d/m/Y', strtotime($r['tanggal_surat'])),
                date('d/m/Y H:i', strtotime($r['tanggal_terima'])),
                $r['asal_nama'],
                $r['asal_unit'] ?? '-',
                $r['perihal'],
                $r['sifat_surat'],
                $r['media_penerimaan'],
                status_text($r['status'])
            ], ';');
        }
    } elseif ($tab === 'surat_keluar') {
        fputcsv($out, ['No', 'Nomor Agenda', 'Nomor Surat Resmi', 'Tanggal Surat', 'Tujuan', 'Unit Tujuan', 'Perihal', 'Pejabat Penyetuju', 'Tanggal Persetujuan', 'Status'], ';');
        $sqlSK = "
            SELECT sk.*, u.unit_name AS unit_tujuan 
            FROM surat_keluar sk 
            LEFT JOIN units u ON u.id = sk.tujuan_unit_id 
            WHERE sk.created_at >= ? AND sk.created_at <= ?
        ";
        $p = [$startDateTime, $endDateTime];
        if ($filterStatus !== '') { $sqlSK .= " AND sk.status = ?"; $p[] = $filterStatus; }
        if ($searchQ !== '') { $sqlSK .= " AND (sk.nomor_agenda LIKE ? OR sk.nomor_surat LIKE ? OR sk.tujuan_nama LIKE ? OR sk.perihal LIKE ?)"; $lk = "%$searchQ%"; $p = array_merge($p, [$lk, $lk, $lk, $lk]); }
        $sqlSK .= " ORDER BY sk.created_at DESC, sk.id DESC";

        $st = $pdo->prepare($sqlSK);
        $st->execute($p);
        $no = 1;
        while ($r = $st->fetch()) {
            fputcsv($out, [
                $no++,
                $r['nomor_agenda'],
                $r['nomor_surat'] ?: 'Belum dinomori',
                $r['tanggal_surat'] ? date('d/m/Y', strtotime($r['tanggal_surat'])) : '-',
                $r['tujuan_nama'],
                $r['unit_tujuan'] ?? '-',
                $r['perihal'],
                $r['nama_pejabat_penyetuju'] ?: '-',
                $r['tanggal_persetujuan'] ? date('d/m/Y H:i', strtotime($r['tanggal_persetujuan'])) : '-',
                status_text($r['status'])
            ], ';');
        }
    } elseif ($tab === 'disposisi') {
        fputcsv($out, ['No', 'Nomor Agenda Surat', 'Perihal Surat', 'Tanggal Disposisi', 'Pemberi Arahan', 'Jabatan', 'Instruksi', 'Unit Tujuan', 'Batas Waktu', 'Status Tindak Lanjut', 'Keterangan Keterlambatan'], ';');
        $sqlD = "
            SELECT d.*, sm.nomor_agenda, sm.perihal, dt.batas_waktu, dt.status AS status_target, dt.catatan AS catatan_target, u.unit_name AS unit_tujuan
            FROM disposisi_tujuan dt
            JOIN disposisi d ON d.id = dt.disposisi_id
            JOIN surat_masuk sm ON sm.id = d.surat_masuk_id
            JOIN units u ON u.id = dt.unit_id
            WHERE d.tanggal_disposisi >= ? AND d.tanggal_disposisi <= ?
        ";
        $p = [$startDateTime, $endDateTime];
        if ($filterUnitId > 0) { $sqlD .= " AND dt.unit_id = ?"; $p[] = $filterUnitId; }
        if ($filterStatus !== '') {
            if ($filterStatus === 'TERLAMBAT') {
                $sqlD .= " AND dt.batas_waktu < CURDATE() AND dt.status NOT IN ('SELESAI','DITUTUP','DIBATALKAN')";
            } else {
                $sqlD .= " AND dt.status = ?";
                $p[] = $filterStatus;
            }
        }
        $sqlD .= " ORDER BY d.tanggal_disposisi DESC, dt.id DESC";

        $st = $pdo->prepare($sqlD);
        $st->execute($p);
        $no = 1;
        while ($r = $st->fetch()) {
            $isLate = ($r['batas_waktu'] && $r['batas_waktu'] < date('Y-m-d') && !in_array($r['status_target'], ['SELESAI','DITUTUP','DIBATALKAN'], true));
            $lateText = $isLate ? 'TERLAMBAT' : 'Tepat Waktu / Dalam Batas';
            fputcsv($out, [
                $no++,
                $r['nomor_agenda'],
                $r['perihal'],
                date('d/m/Y H:i', strtotime($r['tanggal_disposisi'])),
                $r['nama_pemberi_arahan'],
                $r['jabatan_pemberi_arahan'] ?: '-',
                $r['instruksi'],
                $r['unit_tujuan'],
                $r['batas_waktu'] ? date('d/m/Y', strtotime($r['batas_waktu'])) : 'Tidak ditentukan',
                status_text($r['status_target']),
                $lateText
            ], ';');
        }
    } elseif ($tab === 'kinerja_unit') {
        fputcsv($out, ['No', 'Kode Unit', 'Nama Unit Kerja', 'Level Unit', 'Total Disposisi Diterima', 'Selesai / Ditutup', 'Dalam Proses', 'Terlambat (Overdue)', 'Tingkat Kepatuhan (%)'], ';');
        $sqlKinerja = "
            SELECT 
                u.id, u.unit_code, u.unit_name, u.level_unit,
                COUNT(dt.id) AS total_disposisi,
                SUM(CASE WHEN dt.status IN ('SELESAI','DITUTUP') THEN 1 ELSE 0 END) AS total_selesai,
                SUM(CASE WHEN dt.status IN ('DIDISTRIBUSIKAN','DITERIMA','DALAM_PROSES','MENUNGGU_VERIFIKASI') THEN 1 ELSE 0 END) AS total_proses,
                SUM(CASE WHEN dt.batas_waktu IS NOT NULL AND dt.batas_waktu < CURDATE() AND dt.status NOT IN ('SELESAI','DITUTUP','DIBATALKAN') THEN 1 ELSE 0 END) AS total_terlambat
            FROM units u
            LEFT JOIN disposisi_tujuan dt ON dt.unit_id = u.id
            LEFT JOIN disposisi d ON d.id = dt.disposisi_id AND d.tanggal_disposisi >= ? AND d.tanggal_disposisi <= ?
            WHERE u.level_unit IN ('ESELON_I', 'ESELON_II', 'INTERNAL') AND u.is_active = 1
            GROUP BY u.id
            ORDER BY u.level_unit, total_disposisi DESC, u.unit_name ASC
        ";
        $st = $pdo->prepare($sqlKinerja);
        $st->execute([$startDateTime, $endDateTime]);
        $no = 1;
        while ($r = $st->fetch()) {
            $total = (int)$r['total_disposisi'];
            $selesai = (int)$r['total_selesai'];
            $rate = ($total > 0) ? round(($selesai / $total) * 100, 1) : 0;
            fputcsv($out, [
                $no++,
                $r['unit_code'],
                $r['unit_name'],
                $r['level_unit'],
                $total,
                $selesai,
                (int)$r['total_proses'],
                (int)$r['total_terlambat'],
                $rate . '%'
            ], ';');
        }
    }

    audit_log($pdo, 'EXPORT_REPORT', 'reports', null, ['tab' => $tab, 'period' => "$startDate to $endDate"]);
    fclose($out);
    exit;
}

// =============================================================================
// PENGAMBILAN DATA SESUAI TAB YANG AKTIF
// =============================================================================

// Tab 1: Ringkasan Eksekutif
$kpi = [];
$smStatusGroup = [];
$smSifatGroup = [];
$disposisiStatusGroup = [];
$topUnits = [];

if ($tab === 'ringkasan') {
    $st = $pdo->prepare("SELECT COUNT(*) FROM surat_masuk WHERE tanggal_terima >= ? AND tanggal_terima <= ?");
    $st->execute([$startDateTime, $endDateTime]);
    $kpi['total_sm'] = (int)$st->fetchColumn();

    $st = $pdo->prepare("SELECT COUNT(*) FROM surat_keluar WHERE created_at >= ? AND created_at <= ?");
    $st->execute([$startDateTime, $endDateTime]);
    $kpi['total_sk'] = (int)$st->fetchColumn();

    $st = $pdo->prepare("SELECT COUNT(DISTINCT d.id) FROM disposisi d WHERE d.tanggal_disposisi >= ? AND d.tanggal_disposisi <= ?");
    $st->execute([$startDateTime, $endDateTime]);
    $kpi['total_disposisi'] = (int)$st->fetchColumn();

    $st = $pdo->prepare("SELECT COUNT(dt.id) FROM disposisi_tujuan dt JOIN disposisi d ON d.id=dt.disposisi_id WHERE d.tanggal_disposisi >= ? AND d.tanggal_disposisi <= ?");
    $st->execute([$startDateTime, $endDateTime]);
    $kpi['total_target'] = (int)$st->fetchColumn();

    $st = $pdo->prepare("SELECT COUNT(dt.id) FROM disposisi_tujuan dt JOIN disposisi d ON d.id=dt.disposisi_id WHERE d.tanggal_disposisi >= ? AND d.tanggal_disposisi <= ? AND dt.status IN ('SELESAI','DITUTUP')");
    $st->execute([$startDateTime, $endDateTime]);
    $kpi['target_selesai'] = (int)$st->fetchColumn();

    $st = $pdo->prepare("SELECT COUNT(dt.id) FROM disposisi_tujuan dt JOIN disposisi d ON d.id=dt.disposisi_id WHERE d.tanggal_disposisi >= ? AND d.tanggal_disposisi <= ? AND dt.batas_waktu IS NOT NULL AND dt.batas_waktu < CURDATE() AND dt.status NOT IN ('SELESAI','DITUTUP','DIBATALKAN')");
    $st->execute([$startDateTime, $endDateTime]);
    $kpi['target_terlambat'] = (int)$st->fetchColumn();

    $kpi['rate_penyelesaian'] = $kpi['total_target'] > 0 ? round(($kpi['target_selesai'] / $kpi['total_target']) * 100, 1) : 0;

    $st = $pdo->prepare("SELECT status, COUNT(*) AS jml FROM surat_masuk WHERE tanggal_terima >= ? AND tanggal_terima <= ? GROUP BY status ORDER BY jml DESC");
    $st->execute([$startDateTime, $endDateTime]);
    $smStatusGroup = $st->fetchAll();

    $st = $pdo->prepare("SELECT sifat_surat, COUNT(*) AS jml FROM surat_masuk WHERE tanggal_terima >= ? AND tanggal_terima <= ? GROUP BY sifat_surat ORDER BY jml DESC");
    $st->execute([$startDateTime, $endDateTime]);
    $smSifatGroup = $st->fetchAll();

    $st = $pdo->prepare("SELECT dt.status, COUNT(*) AS jml FROM disposisi_tujuan dt JOIN disposisi d ON d.id=dt.disposisi_id WHERE d.tanggal_disposisi >= ? AND d.tanggal_disposisi <= ? GROUP BY dt.status ORDER BY jml DESC");
    $st->execute([$startDateTime, $endDateTime]);
    $disposisiStatusGroup = $st->fetchAll();

    $st = $pdo->prepare("
        SELECT u.unit_name, u.level_unit, COUNT(dt.id) AS total,
               SUM(CASE WHEN dt.status IN ('SELESAI','DITUTUP') THEN 1 ELSE 0 END) AS selesai
        FROM disposisi_tujuan dt
        JOIN disposisi d ON d.id = dt.disposisi_id
        JOIN units u ON u.id = dt.unit_id
        WHERE d.tanggal_disposisi >= ? AND d.tanggal_disposisi <= ?
        GROUP BY u.id
        ORDER BY total DESC
        LIMIT 6
    ");
    $st->execute([$startDateTime, $endDateTime]);
    $topUnits = $st->fetchAll();
}

// Tab 2: Buku Agenda Surat Masuk
$smRows = [];
if ($tab === 'surat_masuk') {
    $sqlSM = "
        SELECT sm.*, u.unit_name AS asal_unit, k.kode AS kode_klas, k.uraian AS uraian_klas
        FROM surat_masuk sm
        LEFT JOIN units u ON u.id = sm.asal_unit_id
        LEFT JOIN klasifikasi_surat k ON k.id = sm.klasifikasi_id
        WHERE sm.tanggal_terima >= ? AND sm.tanggal_terima <= ?
    ";
    $p = [$startDateTime, $endDateTime];
    if ($filterStatus !== '') { $sqlSM .= " AND sm.status = ?"; $p[] = $filterStatus; }
    if ($filterSifat !== '') { $sqlSM .= " AND sm.sifat_surat = ?"; $p[] = $filterSifat; }
    if ($searchQ !== '') {
        $sqlSM .= " AND (sm.nomor_agenda LIKE ? OR sm.nomor_surat LIKE ? OR sm.perihal LIKE ? OR sm.asal_nama LIKE ?)";
        $lk = "%$searchQ%";
        $p = array_merge($p, [$lk, $lk, $lk, $lk]);
    }
    $sqlSM .= " ORDER BY sm.tanggal_terima DESC, sm.id DESC LIMIT 250";
    $st = $pdo->prepare($sqlSM);
    $st->execute($p);
    $smRows = $st->fetchAll();
}

// Tab 3: Buku Agenda Surat Keluar
$skRows = [];
if ($tab === 'surat_keluar') {
    $sqlSK = "
        SELECT sk.*, u.unit_name AS tujuan_unit
        FROM surat_keluar sk
        LEFT JOIN units u ON u.id = sk.tujuan_unit_id
        WHERE sk.created_at >= ? AND sk.created_at <= ?
    ";
    $p = [$startDateTime, $endDateTime];
    if ($filterStatus !== '') { $sqlSK .= " AND sk.status = ?"; $p[] = $filterStatus; }
    if ($searchQ !== '') {
        $sqlSK .= " AND (sk.nomor_agenda LIKE ? OR sk.nomor_surat LIKE ? OR sk.tujuan_nama LIKE ? OR sk.perihal LIKE ?)";
        $lk = "%$searchQ%";
        $p = array_merge($p, [$lk, $lk, $lk, $lk]);
    }
    $sqlSK .= " ORDER BY sk.created_at DESC, sk.id DESC LIMIT 250";
    $st = $pdo->prepare($sqlSK);
    $st->execute($p);
    $skRows = $st->fetchAll();
}

// Tab 4: Rekapitulasi Disposisi & Distribusi
$disposisiRows = [];
if ($tab === 'disposisi') {
    $sqlD = "
        SELECT d.*, sm.nomor_agenda, sm.perihal, dt.batas_waktu, dt.status AS status_target, dt.catatan AS catatan_target, u.unit_name AS unit_tujuan, u.level_unit
        FROM disposisi_tujuan dt
        JOIN disposisi d ON d.id = dt.disposisi_id
        JOIN surat_masuk sm ON sm.id = d.surat_masuk_id
        JOIN units u ON u.id = dt.unit_id
        WHERE d.tanggal_disposisi >= ? AND d.tanggal_disposisi <= ?
    ";
    $p = [$startDateTime, $endDateTime];
    if ($filterUnitId > 0) { $sqlD .= " AND dt.unit_id = ?"; $p[] = $filterUnitId; }
    if ($filterStatus !== '') {
        if ($filterStatus === 'TERLAMBAT') {
            $sqlD .= " AND dt.batas_waktu < CURDATE() AND dt.status NOT IN ('SELESAI','DITUTUP','DIBATALKAN')";
        } else {
            $sqlD .= " AND dt.status = ?";
            $p[] = $filterStatus;
        }
    }
    if ($searchQ !== '') {
        $sqlD .= " AND (sm.nomor_agenda LIKE ? OR sm.perihal LIKE ? OR d.nama_pemberi_arahan LIKE ? OR d.instruksi LIKE ?)";
        $lk = "%$searchQ%";
        $p = array_merge($p, [$lk, $lk, $lk, $lk]);
    }
    $sqlD .= " ORDER BY d.tanggal_disposisi DESC, dt.id DESC LIMIT 250";
    $st = $pdo->prepare($sqlD);
    $st->execute($p);
    $disposisiRows = $st->fetchAll();
}

// Tab 5: Kinerja & Kepatuhan per Unit
$kinerjaRows = [];
if ($tab === 'kinerja_unit') {
    $sqlKinerja = "
        SELECT 
            u.id, u.unit_code, u.unit_name, u.level_unit,
            COUNT(dt.id) AS total_disposisi,
            SUM(CASE WHEN dt.status IN ('SELESAI','DITUTUP') THEN 1 ELSE 0 END) AS total_selesai,
            SUM(CASE WHEN dt.status IN ('DIDISTRIBUSIKAN','DITERIMA','DALAM_PROSES','MENUNGGU_VERIFIKASI') THEN 1 ELSE 0 END) AS total_proses,
            SUM(CASE WHEN dt.batas_waktu IS NOT NULL AND dt.batas_waktu < CURDATE() AND dt.status NOT IN ('SELESAI','DITUTUP','DIBATALKAN') THEN 1 ELSE 0 END) AS total_terlambat
        FROM units u
        LEFT JOIN disposisi_tujuan dt ON dt.unit_id = u.id
        LEFT JOIN disposisi d ON d.id = dt.disposisi_id AND d.tanggal_disposisi >= ? AND d.tanggal_disposisi <= ?
        WHERE u.level_unit IN ('ESELON_I', 'ESELON_II', 'INTERNAL') AND u.is_active = 1
        GROUP BY u.id
        ORDER BY u.level_unit, total_disposisi DESC, u.unit_name ASC
    ";
    $st = $pdo->prepare($sqlKinerja);
    $st->execute([$startDateTime, $endDateTime]);
    $kinerjaRows = $st->fetchAll();
}

require __DIR__ . '/includes/page_top.php';
?>

<style>
/* CSS Khusus Mode Cetak (Print View) */
@media print {
    body { background: #fff !important; color: #000 !important; font-size: 11pt !important; margin: 0; padding: 0; }
    .simple-top, .toolbar, .tabs-wrap, .btn, .no-print, header, nav, .foot-nav { display: none !important; }
    .simple-content { max-width: 100% !important; margin: 0 !important; padding: 0 !important; }
    .panel { border: none !important; box-shadow: none !important; margin: 0 !important; padding: 0 !important; }
    .table-wrap { overflow: visible !important; }
    table { width: 100% !important; border-collapse: collapse !important; border: 1px solid #000 !important; font-size: 9pt !important; }
    th, td { border: 1px solid #333 !important; padding: 6px 8px !important; color: #000 !important; }
    th { background: #f0f0f0 !important; }
    .print-header { display: block !important; }
    .print-signature { display: flex !important; justify-content: space-between; margin-top: 40px; page-break-inside: avoid; }
    .status { border: 1px solid #333 !important; background: transparent !important; color: #000 !important; }
}
.print-header { display: none; margin-bottom: 20px; text-align: center; border-bottom: 3px double #000; padding-bottom: 12px; }
.print-header h2 { margin: 0; font-size: 14pt; letter-spacing: 0.5px; }
.print-header h3 { margin: 2px 0; font-size: 12pt; }
.print-header p { margin: 4px 0 0; font-size: 9pt; color: #333; }
.print-signature { display: none; }
</style>

<!-- KOP RESMI SAAT DICETAK (PRINT ONLY) -->
<div class="print-header">
    <h2>KEMENTERIAN DALAM NEGERI REPUBLIK INDONESIA</h2>
    <h3>DIREKTORAT JENDERAL BINA PEMBANGUNAN DAERAH</h3>
    <h4 style="margin:2px 0;font-weight:700">UNIT LAYANAN ADMINISTRASI (ULA)</h4>
    <p>Jl. TMP Kalibata No. 20, Jakarta Selatan 12750 · Telp/Faks: (021) 7942651-53 · bangda.kemendagri.go.id</p>
    <div style="margin-top:14px;border-top:1px solid #000;padding-top:8px">
        <b style="font-size:12pt;text-transform:uppercase">
            <?= 'LAPORAN REKAPITULASI ' . strtoupper(str_replace('_', ' ', $tab)) ?>
        </b>
        <div style="font-size:10pt;margin-top:3px">
            Periode: <?=date('d F Y', strtotime($startDate))?> s/d <?=date('d F Y', strtotime($endDate))?>
        </div>
    </div>
</div>

<!-- HEADER HALAMAN WEB (NO PRINT) -->
<div class="no-print" style="display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:12px;margin-bottom:14px">
    <div>
        <h1 style="margin:0 0 4px">Laporan & Rekapitulasi Persuratan</h1>
        <p class="muted" style="margin:0">
            Rekapitulasi data surat eksternal, surat internal, disposisi, dan evaluasi kepatuhan tindak lanjut unit Ditjen Bina Pembangunan Daerah.
        </p>
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap">
        <button type="button" class="btn" onclick="window.print()" style="background:#1769aa;color:#fff;padding:8px 14px;font-size:13px">
            🖨️ Cetak Laporan
        </button>
        <?php
        $exportQuery = $_GET;
        $exportQuery['export'] = 'csv';
        $exportUrl = 'laporan.php?' . http_build_query($exportQuery);
        ?>
        <a href="<?=e($exportUrl)?>" class="btn" style="background:#16845b;color:#fff;padding:8px 14px;font-size:13px;text-decoration:none">
            📥 Ekspor Excel / CSV
        </a>
    </div>
</div>

<!-- TAB NAVIGASI LAPORAN (NO PRINT) -->
<div class="no-print tabs-wrap" style="display:flex;gap:8px;flex-wrap:wrap;margin:16px 0 14px;border-bottom:1px solid #d6e0ea;padding-bottom:10px">
    <a href="laporan.php?tab=ringkasan&start_date=<?=e($startDate)?>&end_date=<?=e($endDate)?>" class="btn small" style="<?=$tab==='ringkasan'?'background:#102a43;color:#fff;':'background:#fff;color:#334d6e;border:1px solid #d6e0ea;'?>">
        📊 Ringkasan Eksekutif
    </a>
    <a href="laporan.php?tab=surat_masuk&start_date=<?=e($startDate)?>&end_date=<?=e($endDate)?>" class="btn small" style="<?=$tab==='surat_masuk'?'background:#102a43;color:#fff;':'background:#fff;color:#334d6e;border:1px solid #d6e0ea;'?>">
        ✉️ Rekap Surat Eksternal
    </a>
    <a href="laporan.php?tab=surat_keluar&start_date=<?=e($startDate)?>&end_date=<?=e($endDate)?>" class="btn small" style="<?=$tab==='surat_keluar'?'background:#102a43;color:#fff;':'background:#fff;color:#334d6e;border:1px solid #d6e0ea;'?>">
        ➤ Rekap Surat Internal
    </a>
    <a href="laporan.php?tab=disposisi&start_date=<?=e($startDate)?>&end_date=<?=e($endDate)?>" class="btn small" style="<?=$tab==='disposisi'?'background:#102a43;color:#fff;':'background:#fff;color:#334d6e;border:1px solid #d6e0ea;'?>">
        ⇢ Rekapitulasi Disposisi
    </a>
    <a href="laporan.php?tab=kinerja_unit&start_date=<?=e($startDate)?>&end_date=<?=e($endDate)?>" class="btn small" style="<?=$tab==='kinerja_unit'?'background:#102a43;color:#fff;':'background:#fff;color:#334d6e;border:1px solid #d6e0ea;'?>">
        🏛️ Kinerja Kepatuhan Unit
    </a>
</div>

<!-- FILTER PERIODE & KRITERIA (NO PRINT) -->
<section class="panel pad no-print" style="margin-bottom:20px;background:#f9fbfd">
    <form method="get" class="toolbar" style="margin:0;align-items:flex-end">
        <input type="hidden" name="tab" value="<?=e($tab)?>">

        <label style="min-width:160px">Dari Tanggal:
            <input type="date" name="start_date" value="<?=e($startDate)?>" required>
        </label>

        <label style="min-width:160px">Sampai Tanggal:
            <input type="date" name="end_date" value="<?=e($endDate)?>" required>
        </label>

        <?php if ($tab === 'surat_masuk'): ?>
            <label style="min-width:160px">Status Surat:
                <select name="status">
                    <option value="">-- Semua Status --</option>
                    <?php foreach (['DITERIMA','DIVERIFIKASI','MENUNGGU_DISPOSISI','DIDISPOSISIKAN','DALAM_TINDAK_LANJUT','MENUNGGU_VERIFIKASI','SELESAI','DITUTUP','DIBATALKAN'] as $st): ?>
                        <option value="<?=$st?>" <?=$filterStatus === $st ? 'selected' : ''?>><?=status_text($st)?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label style="min-width:140px">Sifat Surat:
                <select name="sifat">
                    <option value="">-- Semua Sifat --</option>
                    <option value="BIASA" <?=$filterSifat==='BIASA'?'selected':''?>>Biasa</option>
                    <option value="PENTING" <?=$filterSifat==='PENTING'?'selected':''?>>Penting</option>
                    <option value="RAHASIA" <?=$filterSifat==='RAHASIA'?'selected':''?>>Rahasia</option>
                    <option value="SANGAT_RAHASIA" <?=$filterSifat==='SANGAT_RAHASIA'?'selected':''?>>Sangat Rahasia</option>
                </select>
            </label>
            <label style="flex:1;min-width:200px">Kata Kunci:
                <input name="q" value="<?=e($searchQ)?>" placeholder="Cari agenda, nomor, asal...">
            </label>
        <?php elseif ($tab === 'surat_keluar'): ?>
            <label style="min-width:160px">Status:
                <select name="status">
                    <option value="">-- Semua Status --</option>
                    <?php foreach (['DIPERIKSA','DITANDATANGANI','DISPOSISI','SELESAI','KONSEP','MENUNGGU_PERSETUJUAN','DISETUJUI','SUDAH_DINOMORI','DIKIRIM','DIARSIPKAN'] as $st): ?>
                        <option value="<?=$st?>" <?=$filterStatus === $st ? 'selected' : ''?>><?=status_text($st)?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label style="flex:1;min-width:200px">Kata Kunci:
                <input name="q" value="<?=e($searchQ)?>" placeholder="Cari agenda, nomor, tujuan, perihal...">
            </label>
        <?php elseif ($tab === 'disposisi'): ?>
            <label style="min-width:200px">Unit Tujuan:
                <select name="unit_id">
                    <option value="0">-- Seluruh Unit --</option>
                    <?php foreach ($units as $u): ?>
                        <option value="<?=$u['id']?>" <?=$filterUnitId === (int)$u['id'] ? 'selected' : ''?>>
                            <?=e($u['unit_name'])?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label style="min-width:160px">Status Tindak Lanjut:
                <select name="status">
                    <option value="">-- Semua Status --</option>
                    <option value="TERLAMBAT" <?=$filterStatus==='TERLAMBAT'?'selected':''?>>⚠️ Terlambat (Overdue)</option>
                    <?php foreach (['DIDISTRIBUSIKAN','DITERIMA','DALAM_PROSES','MENUNGGU_VERIFIKASI','SELESAI','DITUTUP'] as $st): ?>
                        <option value="<?=$st?>" <?=$filterStatus === $st ? 'selected' : ''?>><?=status_text($st)?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label style="flex:1;min-width:180px">Kata Kunci:
                <input name="q" value="<?=e($searchQ)?>" placeholder="Cari agenda, perihal, arahan...">
            </label>
        <?php endif; ?>

        <div style="display:flex;gap:6px">
            <button type="submit" class="btn primary" style="padding:10px 16px">Tampilkan</button>
            <a href="laporan.php?tab=<?=e($tab)?>&start_date=<?=date('Y-m-01')?>&end_date=<?=date('Y-m-d')?>" class="btn" style="background:#fff;border:1px solid #d6e0ea;color:#66788a;padding:10px 14px">Reset</a>
        </div>
    </form>
</section>

<!-- =========================================================================
     KONTEN TAB 1: RINGKASAN EKSEKUTIF
     ========================================================================= -->
<?php if ($tab === 'ringkasan'): ?>
    <section class="kpi-grid" style="margin-bottom:20px">
        <article class="kpi">
            <span>Surat Eksternal Periode Ini</span>
            <strong><?=number_format($kpi['total_sm'])?></strong>
            <small>Surat teregistrasi di ULA</small>
        </article>
        <article class="kpi">
            <span>Surat Internal Periode Ini</span>
            <strong><?=number_format($kpi['total_sk'])?></strong>
            <small>Nota dinas & surat internal</small>
        </article>
        <article class="kpi">
            <span>Lembar Disposisi Tercatat</span>
            <strong><?=number_format($kpi['total_disposisi'])?></strong>
            <small><?=number_format($kpi['total_target'])?> penugasan ke unit kerja</small>
        </article>
        <article class="kpi" style="border-left:4px solid #16845b">
            <span>Tingkat Kepatuhan Selesai</span>
            <strong style="color:#16845b"><?=$kpi['rate_penyelesaian']?>%</strong>
            <small><?=number_format($kpi['target_selesai'])?> dari <?=number_format($kpi['total_target'])?> penugasan selesai</small>
        </article>
    </section>

    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:18px;margin-bottom:20px">
        <!-- Rekap Status Surat Eksternal -->
        <div class="panel pad" style="margin:0">
            <h3 style="margin:0 0 12px;font-size:15px;color:#102a43">Distribusi Status Surat Eksternal</h3>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr><th>Status Administrasi</th><th style="text-align:right">Jumlah Surat</th></tr>
                    </thead>
                    <tbody>
                        <?php if (empty($smStatusGroup)): ?>
                            <tr><td colspan="2" class="empty">Tidak ada surat eksternal pada periode ini.</td></tr>
                        <?php else: foreach ($smStatusGroup as $st): ?>
                            <tr>
                                <td><span class="status blue"><?=e(status_text($st['status']))?></span></td>
                                <td style="text-align:right"><b><?=number_format((int)$st['jml'])?></b></td>
                            </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Rekap Status Tindak Lanjut Disposisi -->
        <div class="panel pad" style="margin:0">
            <h3 style="margin:0 0 12px;font-size:15px;color:#102a43">Status Tindak Lanjut Penugasan Unit</h3>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr><th>Status Tindak Lanjut</th><th style="text-align:right">Jumlah Penugasan</th></tr>
                    </thead>
                    <tbody>
                        <?php if (empty($disposisiStatusGroup)): ?>
                            <tr><td colspan="2" class="empty">Tidak ada penugasan disposisi pada periode ini.</td></tr>
                        <?php else: foreach ($disposisiStatusGroup as $dst): ?>
                            <tr>
                                <td>
                                    <span class="status <?=$dst['status']==='SELESAI'||$dst['status']==='DITUTUP'?'green':($dst['status']==='DALAM_PROSES'?'amber':'blue')?>">
                                        <?=e(status_text($dst['status']))?>
                                    </span>
                                </td>
                                <td style="text-align:right"><b><?=number_format((int)$dst['jml'])?></b></td>
                            </tr>
                        <?php endforeach; endif; ?>
                        <?php if ($kpi['target_terlambat'] > 0): ?>
                            <tr style="background:#fffafa">
                                <td><span class="status red">⚠️ Terlambat Melewati Batas Waktu</span></td>
                                <td style="text-align:right;color:#bb3b3b"><b><?=number_format($kpi['target_terlambat'])?></b></td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- Top Unit Penerima Disposisi -->
    <section class="panel pad">
        <h3 style="margin:0 0 12px;font-size:15px;color:#102a43">Unit Kerja Penerima Disposisi Terbanyak</h3>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Unit Kerja (Eselon I / II)</th>
                        <th>Level Unit</th>
                        <th style="text-align:center">Total Disposisi</th>
                        <th style="text-align:center">Selesai</th>
                        <th>Tingkat Penyelesaian</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($topUnits)): ?>
                        <tr><td colspan="5" class="empty">Belum ada data disposisi unit pada periode ini.</td></tr>
                    <?php else: foreach ($topUnits as $tu): 
                        $rate = (int)$tu['total'] > 0 ? round(((int)$tu['selesai'] / (int)$tu['total']) * 100, 1) : 0;
                    ?>
                        <tr>
                            <td><b><?=e($tu['unit_name'])?></b></td>
                            <td><?=e($tu['level_unit'])?></td>
                            <td style="text-align:center"><b><?=number_format((int)$tu['total'])?></b></td>
                            <td style="text-align:center;color:#16845b"><b><?=number_format((int)$tu['selesai'])?></b></td>
                            <td>
                                <div style="display:flex;align-items:center;gap:8px">
                                    <div style="flex:1;background:#e5ebf1;border-radius:10px;height:8px;overflow:hidden">
                                        <div style="background:<?=$rate>=80?'#16845b':($rate>=50?'#a96908':'#bb3b3b')?>;height:100%;width:<?=$rate?>%"></div>
                                    </div>
                                    <span style="font-size:11px;font-weight:700"><?=$rate?>%</span>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </section>

<!-- =========================================================================
     KONTEN TAB 2: REKAP SURAT EKSTERNAL
     ========================================================================= -->
<?php elseif ($tab === 'surat_masuk'): ?>
    <section class="panel pad">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;flex-wrap:wrap">
            <h2 style="margin:0">Rekap Surat Eksternal</h2>
            <small class="muted">Total <?=count($smRows)?> surat ditemukan pada periode <?=date('d/m/Y', strtotime($startDate))?> - <?=date('d/m/Y', strtotime($endDate))?></small>
        </div>

        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th style="width:40px">No</th>
                        <th>Nomor Agenda</th>
                        <th>Nomor & Tanggal Surat</th>
                        <th>Tanggal Terima</th>
                        <th>Asal Pengirim</th>
                        <th>Perihal</th>
                        <th>Sifat</th>
                        <th>Status Administrasi</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($smRows)): ?>
                        <tr><td colspan="8" class="empty">Tidak ada data surat eksternal untuk filter ini.</td></tr>
                    <?php else: $no = 1; foreach ($smRows as $r): ?>
                        <tr>
                            <td><?=$no++?></td>
                            <td><b><?=e($r['nomor_agenda'])?></b></td>
                            <td>
                                <b><?=e($r['nomor_surat'])?></b>
                                <small>Tgl: <?=date('d-m-Y', strtotime($r['tanggal_surat']))?></small>
                            </td>
                            <td><?=date('d-m-Y H:i', strtotime($r['tanggal_terima']))?></td>
                            <td>
                                <?=e($r['asal_nama'])?>
                                <?php if (!empty($r['asal_unit'])): ?><small style="color:#71849a"><?=e($r['asal_unit'])?></small><?php endif; ?>
                            </td>
                            <td>
                                <?=e($r['perihal'])?>
                                <?php if (!empty($r['kode_klas'])): ?><small style="color:#71849a">Klas: <?=e($r['kode_klas'])?></small><?php endif; ?>
                            </td>
                            <td><span class="status blue"><?=e($r['sifat_surat'])?></span></td>
                            <td><span class="status blue"><?=e(status_text($r['status']))?></span></td>
                        </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </section>

<!-- =========================================================================
     KONTEN TAB 3: REKAP SURAT INTERNAL
     ========================================================================= -->
<?php elseif ($tab === 'surat_keluar'): ?>
    <section class="panel pad">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;flex-wrap:wrap">
            <h2 style="margin:0">Rekap Surat Internal</h2>
            <small class="muted">Total <?=count($skRows)?> surat keluar pada periode <?=date('d/m/Y', strtotime($startDate))?> - <?=date('d/m/Y', strtotime($endDate))?></small>
        </div>

        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th style="width:40px">No</th>
                        <th>Nomor Agenda</th>
                        <th>Nomor Surat Resmi</th>
                        <th>Tanggal Surat</th>
                        <th>Tujuan / Penerima</th>
                        <th>Perihal</th>
                        <th>Persetujuan</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($skRows)): ?>
                        <tr><td colspan="8" class="empty">Tidak ada data surat internal untuk filter ini.</td></tr>
                    <?php else: $no = 1; foreach ($skRows as $r): ?>
                        <tr>
                            <td><?=$no++?></td>
                            <td><b><?=e($r['nomor_agenda'])?></b></td>
                            <td><?=e($r['nomor_surat'] ?: 'Belum dinomori')?></td>
                            <td><?=e($r['tanggal_surat'] ? date('d-m-Y', strtotime($r['tanggal_surat'])) : '-')?></td>
                            <td>
                                <b><?=e($r['tujuan_nama'])?></b>
                                <?php if (!empty($r['unit_tujuan'])): ?><small style="color:#71849a"><?=e($r['unit_tujuan'])?></small><?php endif; ?>
                            </td>
                            <td><?=e($r['perihal'])?></td>
                            <td>
                                <?=e($r['nama_pejabat_penyetuju'] ?: '-')?>
                                <?php if ($r['tanggal_persetujuan']): ?><small><?=date('d-m-Y', strtotime($r['tanggal_persetujuan']))?></small><?php endif; ?>
                            </td>
                            <td><span class="status blue"><?=e(status_text($r['status']))?></span></td>
                        </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </section>

<!-- =========================================================================
     KONTEN TAB 4: REKAPITULASI DISPOSISI
     ========================================================================= -->
<?php elseif ($tab === 'disposisi'): ?>
    <section class="panel pad">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;flex-wrap:wrap">
            <h2 style="margin:0">Rekapitulasi Disposisi & Distribusi Tindak Lanjut</h2>
            <small class="muted">Total <?=count($disposisiRows)?> penugasan tercatat</small>
        </div>

        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th style="width:40px">No</th>
                        <th>Agenda Surat</th>
                        <th>Tanggal Disposisi</th>
                        <th>Pemberi Arahan</th>
                        <th>Instruksi Pimpinan</th>
                        <th>Unit Tujuan</th>
                        <th>Batas Waktu</th>
                        <th>Status Tindak Lanjut</th>
                        <th>Kepatuhan</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($disposisiRows)): ?>
                        <tr><td colspan="9" class="empty">Tidak ada data disposisi untuk filter ini.</td></tr>
                    <?php else: $no = 1; foreach ($disposisiRows as $r): 
                        $isLate = ($r['batas_waktu'] && $r['batas_waktu'] < date('Y-m-d') && !in_array($r['status_target'], ['SELESAI','DITUTUP','DIBATALKAN'], true));
                    ?>
                        <tr style="<?=$isLate ? 'background:#fffafa' : ''?>">
                            <td><?=$no++?></td>
                            <td>
                                <b><?=e($r['nomor_agenda'])?></b>
                                <small><?=e($r['perihal'])?></small>
                            </td>
                            <td><?=date('d-m-Y H:i', strtotime($r['tanggal_disposisi']))?></td>
                            <td>
                                <b><?=e($r['nama_pemberi_arahan'])?></b>
                                <small><?=e($r['jabatan_pemberi_arahan'] ?: '-')?></small>
                            </td>
                            <td><?=e($r['instruksi'])?></td>
                            <td><b><?=e($r['unit_tujuan'])?></b></td>
                            <td><?=e($r['batas_waktu'] ? date('d-m-Y', strtotime($r['batas_waktu'])) : '-')?></td>
                            <td>
                                <span class="status <?=$r['status_target']==='SELESAI'||$r['status_target']==='DITUTUP'?'green':($r['status_target']==='DALAM_PROSES'?'amber':'blue')?>">
                                    <?=e(status_text($r['status_target']))?>
                                </span>
                            </td>
                            <td>
                                <?php if ($isLate): ?>
                                    <span class="status red">Terlambat</span>
                                <?php elseif ($r['status_target'] === 'SELESAI' || $r['status_target'] === 'DITUTUP'): ?>
                                    <span class="status green">Selesai</span>
                                <?php else: ?>
                                    <span class="status blue">Sesuai Jadwal</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </section>

<!-- =========================================================================
     KONTEN TAB 5: KINERJA KEPATUHAN UNIT (ESELON I / II)
     ========================================================================= -->
<?php elseif ($tab === 'kinerja_unit'): ?>
    <section class="panel pad">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;flex-wrap:wrap">
            <div>
                <h2 style="margin:0">Kinerja & Kepatuhan Tindak Lanjut per Unit Kerja</h2>
                <p class="muted" style="margin:2px 0 0;font-size:12px">Evaluasi kecepatan dan persentase penyelesaian arahan pimpinan oleh unit kerja Ditjen Bangda.</p>
            </div>
            <small class="muted">Periode: <?=date('d/m/Y', strtotime($startDate))?> s/d <?=date('d/m/Y', strtotime($endDate))?></small>
        </div>

        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th style="width:40px">No</th>
                        <th>Kode</th>
                        <th>Unit Kerja Ditjen Bangda</th>
                        <th>Level Unit</th>
                        <th style="text-align:center">Total Diterima</th>
                        <th style="text-align:center">Selesai</th>
                        <th style="text-align:center">Dalam Proses</th>
                        <th style="text-align:center">Terlambat</th>
                        <th style="min-width:160px">Tingkat Penyelesaian (%)</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($kinerjaRows)): ?>
                        <tr><td colspan="9" class="empty">Tidak ada data unit kerja.</td></tr>
                    <?php else: $no = 1; foreach ($kinerjaRows as $k): 
                        $total = (int)$k['total_disposisi'];
                        $selesai = (int)$k['total_selesai'];
                        $proses = (int)$k['total_proses'];
                        $telat = (int)$k['total_terlambat'];
                        $rate = ($total > 0) ? round(($selesai / $total) * 100, 1) : 0;
                    ?>
                        <tr>
                            <td><?=$no++?></td>
                            <td><code><?=e($k['unit_code'])?></code></td>
                            <td><b><?=e($k['unit_name'])?></b></td>
                            <td><small><?=e($k['level_unit'])?></small></td>
                            <td style="text-align:center"><b><?=number_format($total)?></b></td>
                            <td style="text-align:center;color:#16845b"><b><?=number_format($selesai)?></b></td>
                            <td style="text-align:center;color:#a96908"><?=number_format($proses)?></td>
                            <td style="text-align:center;color:#bb3b3b"><b><?=number_format($telat)?></b></td>
                            <td>
                                <div style="display:flex;align-items:center;gap:8px">
                                    <div style="flex:1;background:#e5ebf1;border-radius:10px;height:8px;overflow:hidden">
                                        <div style="background:<?=$rate>=80?'#16845b':($rate>=50?'#a96908':'#bb3b3b')?>;height:100%;width:<?=$rate?>%"></div>
                                    </div>
                                    <span style="font-size:12px;font-weight:700"><?=$rate?>%</span>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </section>
<?php endif; ?>

<!-- LEMBAR PENGESAHAN TANDA TANGAN (HANYA MUNCUL SAAT CETAK / PRINT) -->
<div class="print-signature">
    <div style="text-align:center;width:250px">
        <p style="margin:0">Petugas Pencatat Laporan,</p>
        <div style="height:65px"></div>
        <p style="margin:0;font-weight:700;text-decoration:underline"><?=e($_SESSION['user']['name'] ?? 'Petugas ULA')?></p>
        <p style="margin:2px 0 0;font-size:9pt;color:#555">Unit Layanan Administrasi</p>
    </div>

    <div style="text-align:center;width:250px">
        <p style="margin:0">Jakarta, <?=date('d F Y')?></p>
        <p style="margin:2px 0 0">Mengetahui,<br><b>Koordinator Unit Layanan Administrasi</b></p>
        <div style="height:55px"></div>
        <p style="margin:0;font-weight:700;text-decoration:underline">....................................................</p>
        <p style="margin:2px 0 0;font-size:9pt;color:#555">NIP. .................................................</p>
    </div>
</div>

<?php require __DIR__ . '/includes/page_bottom.php'; ?>

