<?php
declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';
require_login();
if (is_operator_unit()) {
    header('Location: surat_keluar.php');
    exit;
}

// =============================================================================
// FILTER PERIODE & UNIT TUJUAN
// =============================================================================
$currentYear  = (int)date('Y');
$currentMonth = (int)date('n');

$filterPeriod = $_GET['period'] ?? 'bulan_ini';
$filterYear   = (int)($_GET['year'] ?? $currentYear);
$filterMonth  = (int)($_GET['month'] ?? $currentMonth);
$filterUnitId = (int)($_GET['unit_id'] ?? 0);

// Hitung rentang tanggal berdasarkan pilihan periode
$startDate = '';
$endDate   = '';

switch ($filterPeriod) {
    case 'hari_ini':
        $startDate = date('Y-m-d');
        $endDate   = date('Y-m-d');
        $labelPeriode = 'Hari ini (' . date('d M Y') . ')';
        break;
    case 'tahun_ini':
        $startDate = sprintf('%04d-01-01', $filterYear);
        $endDate   = sprintf('%04d-12-31', $filterYear);
        $labelPeriode = 'Tahun ' . $filterYear;
        break;
    case 'triwulan_ini':
        $q = (int)ceil($currentMonth / 3);
        $qStartMonth = ($q - 1) * 3 + 1;
        $qEndMonth   = $q * 3;
        $startDate = sprintf('%04d-%02d-01', $filterYear, $qStartMonth);
        $endDate   = date('Y-m-t', strtotime(sprintf('%04d-%02d-01', $filterYear, $qEndMonth)));
        $labelPeriode = 'Triwulan ' . $q . ' ' . $filterYear;
        break;
    case 'semua':
        $startDate = '2000-01-01';
        $endDate   = '2099-12-31';
        $labelPeriode = 'Seluruh Waktu (Kumulatif)';
        break;
    case 'custom':
        $startDate = $_GET['start_date'] ?? date('Y-m-01');
        $endDate   = $_GET['end_date'] ?? date('Y-m-d');
        $labelPeriode = date('d/m/Y', strtotime($startDate)) . ' s/d ' . date('d/m/Y', strtotime($endDate));
        break;
    case 'bulan_ini':
    default:
        $filterPeriod = 'bulan_ini';
        $startDate = sprintf('%04d-%02d-01', $filterYear, $filterMonth);
        $endDate   = date('Y-m-t', strtotime($startDate));
        $bulanNames = [1=>'Januari','Februari','Maret','April','Mei','Juni','Juli','Agustus','September','Oktober','November','Desember'];
        $labelPeriode = ($bulanNames[$filterMonth] ?? 'Bulan') . ' ' . $filterYear;
        break;
}

$startDateTime = $startDate . ' 00:00:00';
$endDateTime   = $endDate . ' 23:59:59';

// =============================================================================
// 1. STATISTIK PERSURATAN AKTUAL (TANPA DUPLIKASI)
// =============================================================================

// Total Surat Masuk Aktual
$stmt = $pdo->prepare('SELECT COUNT(DISTINCT id) FROM surat_masuk WHERE tanggal_terima >= ? AND tanggal_terima <= ?');
$stmt->execute([$startDateTime, $endDateTime]);
$totalSM = (int)$stmt->fetchColumn();

// Total Surat Keluar Aktual
$stmt = $pdo->prepare('SELECT COUNT(DISTINCT id) FROM surat_keluar WHERE created_at >= ? AND created_at <= ?');
$stmt->execute([$startDateTime, $endDateTime]);
$totalSK = (int)$stmt->fetchColumn();

// Disposisi Aktif dalam Periode
$sqlD = "SELECT COUNT(DISTINCT d.id) FROM disposisi d WHERE d.tanggal_disposisi >= ? AND d.tanggal_disposisi <= ?";
$stD = $pdo->prepare($sqlD);
$stD->execute([$startDateTime, $endDateTime]);
$totalDisposisi = (int)$stD->fetchColumn();

// Penugasan Unit Belum Selesai (Dalam Proses / Menunggu)
$sqlPending = "
    SELECT COUNT(DISTINCT dt.id) 
    FROM disposisi_tujuan dt 
    JOIN disposisi d ON d.id = dt.disposisi_id 
    WHERE d.tanggal_disposisi >= ? AND d.tanggal_disposisi <= ? 
      AND dt.status NOT IN ('SELESAI', 'DITUTUP', 'DIBATALKAN')
";
$pPending = [$startDateTime, $endDateTime];
if ($filterUnitId > 0) {
    $sqlPending .= " AND dt.unit_id = ?";
    $pPending[] = $filterUnitId;
}
$stPending = $pdo->prepare($sqlPending);
$stPending->execute($pPending);
$totalBelumSelesai = (int)$stPending->fetchColumn();

// Penugasan Unit Selesai
$sqlSelesai = "
    SELECT COUNT(DISTINCT dt.id) 
    FROM disposisi_tujuan dt 
    JOIN disposisi d ON d.id = dt.disposisi_id 
    WHERE d.tanggal_disposisi >= ? AND d.tanggal_disposisi <= ? 
      AND dt.status IN ('SELESAI', 'DITUTUP')
";
$pSelesai = [$startDateTime, $endDateTime];
if ($filterUnitId > 0) {
    $sqlSelesai .= " AND dt.unit_id = ?";
    $pSelesai[] = $filterUnitId;
}
$stSelesai = $pdo->prepare($sqlSelesai);
$stSelesai->execute($pSelesai);
$totalSelesai = (int)$stSelesai->fetchColumn();

// Total Penugasan Keseluruhan (Untuk Menghitung % Kepatuhan)
$totalPenugasan = $totalBelumSelesai + $totalSelesai;
$ratePenyelesaian = ($totalPenugasan > 0) ? round(($totalSelesai / $totalPenugasan) * 100, 1) : 0.0;

// Penugasan yang Terlambat (Melewati Tenggat Batas Waktu)
$sqlLate = "
    SELECT COUNT(DISTINCT dt.id) 
    FROM disposisi_tujuan dt 
    JOIN disposisi d ON d.id = dt.disposisi_id 
    WHERE dt.batas_waktu IS NOT NULL 
      AND dt.batas_waktu < CURDATE() 
      AND dt.status NOT IN ('SELESAI', 'DITUTUP', 'DIBATALKAN')
      AND d.status = 'AKTIF'
";
$pLate = [];
if ($filterUnitId > 0) {
    $sqlLate .= " AND dt.unit_id = ?";
    $pLate[] = $filterUnitId;
}
$stLate = $pdo->prepare($sqlLate);
$stLate->execute($pLate);
$totalTerlambat = (int)$stLate->fetchColumn();

// Penugasan Mendekati Tenggat (H-3 s.d. Hari-H)
$sqlDueSoon = "
    SELECT COUNT(DISTINCT dt.id) 
    FROM disposisi_tujuan dt 
    JOIN disposisi d ON d.id = dt.disposisi_id 
    WHERE dt.batas_waktu IS NOT NULL 
      AND dt.batas_waktu >= CURDATE() 
      AND dt.batas_waktu <= DATE_ADD(CURDATE(), INTERVAL 3 DAY)
      AND dt.status NOT IN ('SELESAI', 'DITUTUP', 'DIBATALKAN')
      AND d.status = 'AKTIF'
";
$pDue = [];
if ($filterUnitId > 0) {
    $sqlDueSoon .= " AND dt.unit_id = ?";
    $pDue[] = $filterUnitId;
}
$stDue = $pdo->prepare($sqlDueSoon);
$stDue->execute($pDue);
$totalDueSoon = (int)$stDue->fetchColumn();

// =============================================================================
// 2. DATA GRAFIK BULANAN AKTUAL (TREN PERSURATAN SEPANJANG TAHUN)
// =============================================================================
$chartYear = $filterYear;
$monthShortLabels = [1=>'Jan','Feb','Mar','Apr','Mei','Jun','Jul','Agu','Sep','Okt','Nov','Des'];

// Inisialisasi data 12 bulan
$monthlyStats = [];
for ($m = 1; $m <= 12; $m++) {
    $monthlyStats[$m] = [
        'label'   => $monthShortLabels[$m],
        'masuk'   => 0,
        'keluar'  => 0,
        'selesai' => 0
    ];
}

// Surat Masuk per bulan pada tahun terpilih
$st = $pdo->prepare("
    SELECT MONTH(tanggal_terima) AS bln, COUNT(DISTINCT id) AS total 
    FROM surat_masuk 
    WHERE YEAR(tanggal_terima) = ? 
    GROUP BY MONTH(tanggal_terima)
");
$st->execute([$chartYear]);
while ($r = $st->fetch()) {
    $b = (int)$r['bln'];
    if (isset($monthlyStats[$b])) {
        $monthlyStats[$b]['masuk'] = (int)$r['total'];
    }
}

// Surat Keluar per bulan pada tahun terpilih
$st = $pdo->prepare("
    SELECT MONTH(created_at) AS bln, COUNT(DISTINCT id) AS total 
    FROM surat_keluar 
    WHERE YEAR(created_at) = ? 
    GROUP BY MONTH(created_at)
");
$st->execute([$chartYear]);
while ($r = $st->fetch()) {
    $b = (int)$r['bln'];
    if (isset($monthlyStats[$b])) {
        $monthlyStats[$b]['keluar'] = (int)$r['total'];
    }
}

// Disposisi selesai per bulan
$st = $pdo->prepare("
    SELECT MONTH(d.tanggal_disposisi) AS bln, COUNT(DISTINCT dt.id) AS total 
    FROM disposisi_tujuan dt 
    JOIN disposisi d ON d.id = dt.disposisi_id 
    WHERE YEAR(d.tanggal_disposisi) = ? AND dt.status IN ('SELESAI', 'DITUTUP') 
    GROUP BY MONTH(d.tanggal_disposisi)
");
$st->execute([$chartYear]);
while ($r = $st->fetch()) {
    $b = (int)$r['bln'];
    if (isset($monthlyStats[$b])) {
        $monthlyStats[$b]['selesai'] = (int)$r['total'];
    }
}

// Hitung nilai maksimum untuk skala tinggi grafik batang
$maxChartVal = 1;
foreach ($monthlyStats as $ms) {
    if ($ms['masuk'] > $maxChartVal)   $maxChartVal = $ms['masuk'];
    if ($ms['keluar'] > $maxChartVal)  $maxChartVal = $ms['keluar'];
    if ($ms['selesai'] > $maxChartVal) $maxChartVal = $ms['selesai'];
}

// =============================================================================
// 3. DAFTAR DISPOSISI TERLAMBAT (OVERDUE LIST)
// =============================================================================
$sqlOverdueList = "
    SELECT 
        dt.id AS target_id, dt.batas_waktu, dt.status AS status_target, dt.catatan,
        DATEDIFF(CURDATE(), dt.batas_waktu) AS hari_terlambat,
        u.unit_name, sm.nomor_agenda, sm.perihal, sm.nomor_surat, d.nama_pemberi_arahan
    FROM disposisi_tujuan dt
    JOIN disposisi d ON d.id = dt.disposisi_id
    JOIN surat_masuk sm ON sm.id = d.surat_masuk_id
    JOIN units u ON u.id = dt.unit_id
    WHERE dt.batas_waktu IS NOT NULL 
      AND dt.batas_waktu < CURDATE() 
      AND dt.status NOT IN ('SELESAI', 'DITUTUP', 'DIBATALKAN')
      AND d.status = 'AKTIF'
";
$pOL = [];
if ($filterUnitId > 0) {
    $sqlOverdueList .= " AND dt.unit_id = ?";
    $pOL[] = $filterUnitId;
}
$sqlOverdueList .= " ORDER BY dt.batas_waktu ASC LIMIT 10";
$stOL = $pdo->prepare($sqlOverdueList);
$stOL->execute($pOL);
$overdueList = $stOL->fetchAll();

// =============================================================================
// 4. DAFTAR DISPOSISI MENDEKATI TENGGAT (DUE SOON LIST)
// =============================================================================
$sqlDueSoonList = "
    SELECT 
        dt.id AS target_id, dt.batas_waktu, dt.status AS status_target, dt.catatan,
        DATEDIFF(dt.batas_waktu, CURDATE()) AS sisa_hari,
        u.unit_name, sm.nomor_agenda, sm.perihal, sm.nomor_surat, d.nama_pemberi_arahan
    FROM disposisi_tujuan dt
    JOIN disposisi d ON d.id = dt.disposisi_id
    JOIN surat_masuk sm ON sm.id = d.surat_masuk_id
    JOIN units u ON u.id = dt.unit_id
    WHERE dt.batas_waktu IS NOT NULL 
      AND dt.batas_waktu >= CURDATE() 
      AND dt.batas_waktu <= DATE_ADD(CURDATE(), INTERVAL 3 DAY)
      AND dt.status NOT IN ('SELESAI', 'DITUTUP', 'DIBATALKAN')
      AND d.status = 'AKTIF'
";
$pDSL = [];
if ($filterUnitId > 0) {
    $sqlDueSoonList .= " AND dt.unit_id = ?";
    $pDSL[] = $filterUnitId;
}
$sqlDueSoonList .= " ORDER BY dt.batas_waktu ASC LIMIT 10";
$stDSL = $pdo->prepare($sqlDueSoonList);
$stDSL->execute($pDSL);
$dueSoonList = $stDSL->fetchAll();

// =============================================================================
// 5. REKAPITULASI KINERJA PENYELESAIAN PER UNIT TUJUAN (ESELON I / II)
// =============================================================================
$sqlUnitPerformance = "
    SELECT 
        u.id, u.unit_code, u.unit_name, u.level_unit,
        COUNT(DISTINCT dt.id) AS total_disposisi,
        COUNT(DISTINCT CASE WHEN dt.status IN ('SELESAI', 'DITUTUP') THEN dt.id END) AS selesai,
        COUNT(DISTINCT CASE WHEN dt.status IN ('DIDISTRIBUSIKAN', 'DITERIMA', 'DALAM_PROSES', 'MENUNGGU_VERIFIKASI') THEN dt.id END) AS dalam_proses,
        COUNT(DISTINCT CASE WHEN dt.batas_waktu IS NOT NULL AND dt.batas_waktu < CURDATE() AND dt.status NOT IN ('SELESAI', 'DITUTUP', 'DIBATALKAN') THEN dt.id END) AS terlambat
    FROM units u
    LEFT JOIN disposisi_tujuan dt ON dt.unit_id = u.id
    LEFT JOIN disposisi d ON d.id = dt.disposisi_id AND d.tanggal_disposisi >= ? AND d.tanggal_disposisi <= ?
    WHERE u.level_unit IN ('ESELON_I', 'ESELON_II') AND u.is_active = 1
";
$pUP = [$startDateTime, $endDateTime];
if ($filterUnitId > 0) {
    $sqlUnitPerformance .= " AND u.id = ?";
    $pUP[] = $filterUnitId;
}
$sqlUnitPerformance .= " GROUP BY u.id ORDER BY total_disposisi DESC, u.unit_name ASC";
$stUP = $pdo->prepare($sqlUnitPerformance);
$stUP->execute($pUP);
$unitPerformance = $stUP->fetchAll();

// Master Units untuk dropdown filter
$masterUnits = $pdo->query("SELECT id, unit_name, level_unit FROM units WHERE level_unit IN ('ESELON_I', 'ESELON_II') AND is_active = 1 ORDER BY level_unit, unit_name")->fetchAll();

// Surat terbaru masuk
$latestSM = $pdo->query('SELECT nomor_agenda, perihal, asal_nama, tanggal_terima, status FROM surat_masuk ORDER BY tanggal_terima DESC LIMIT 6')->fetchAll();

// Data Pengguna
$displayName = $_SESSION['user']['name'];
$unreadNotif = get_unread_notification_count($pdo, (int)$_SESSION['user']['id']);
$unreadUrgent = get_urgent_notification_count($pdo, (int)$_SESSION['user']['id']);

$roleLabels = [
    'SUPER_ADMIN'      => 'Administrator',
    'ADMIN_PERSURATAN' => 'Petugas Persuratan ULA',
];
$userRoles = $_SESSION['user']['roles'] ?? [];
$userRoleTexts = array_map(fn($r) => $roleLabels[$r] ?? $r, $userRoles);
$userRoleDisplay = !empty($userRoleTexts) ? implode(', ', $userRoleTexts) : 'Petugas ULA';

$bulanIndo = [1=>'Januari','Februari','Maret','April','Mei','Juni','Juli','Agustus','September','Oktober','November','Desember'];
$tanggalHariIni = date('d') . ' ' . $bulanIndo[(int)date('n')] . ' ' . date('Y');
?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Dashboard Eksekutif | SIPAS-BANGDA</title>
    <link rel="stylesheet" href="assets/app.css">
    <style>
        /* Gaya Khusus Komponen Dashboard Eksekutif */
        .exec-grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 16px; margin: 18px 0; }
        .kpi-card { background: #fff; border: 1px solid var(--line); border-radius: 12px; padding: 20px; box-shadow: 0 3px 12px rgba(16,42,67,0.04); display: flex; flex-direction: column; justify-content: space-between; position: relative; overflow: hidden; }
        .kpi-card::before { content: ""; position: absolute; left: 0; top: 0; bottom: 0; width: 4px; }
        .kpi-card.blue::before { background: #1769aa; }
        .kpi-card.amber::before { background: #d97706; }
        .kpi-card.green::before { background: #16845b; }
        .kpi-card.red::before { background: #bb3b3b; }
        .kpi-card .card-head { display: flex; justify-content: space-between; align-items: flex-start; }
        .kpi-card .card-title { font-size: 12px; color: var(--muted); font-weight: 700; text-transform: uppercase; letter-spacing: 0.6px; }
        .kpi-card .card-icon { width: 36px; height: 36px; border-radius: 8px; display: grid; place-items: center; font-size: 16px; }
        .kpi-card.blue .card-icon { background: #eaf3fb; color: #1769aa; }
        .kpi-card.amber .card-icon { background: #fff4df; color: #d97706; }
        .kpi-card.green .card-icon { background: #e8f6ef; color: #16845b; }
        .kpi-card.red .card-icon { background: #ffeded; color: #bb3b3b; }
        .kpi-card .card-val { font-size: 32px; font-weight: 800; color: var(--navy); margin: 12px 0 4px; line-height: 1; }
        .kpi-card .card-sub { font-size: 11px; color: var(--muted); }

        /* Grafik Batang Bulanan (Pure Responsive SVG / CSS) */
        .chart-box { background: #fff; border: 1px solid var(--line); border-radius: 12px; padding: 22px; box-shadow: 0 3px 12px rgba(16,42,67,0.04); margin-bottom: 22px; }
        .chart-head { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; margin-bottom: 20px; }
        .chart-legend { display: flex; gap: 16px; font-size: 12px; align-items: center; }
        .legend-item { display: inline-flex; align-items: center; gap: 6px; font-weight: 600; color: #334d6e; }
        .legend-color { width: 12px; height: 12px; border-radius: 3px; display: inline-block; }
        .bar-chart-container { display: flex; align-items: flex-end; gap: 8px; height: 220px; padding-top: 25px; border-bottom: 1px solid #d6e0ea; position: relative; }
        .chart-month-col { flex: 1; display: flex; flex-direction: column; align-items: center; height: 100%; justify-content: flex-end; position: relative; }
        .bars-group { display: flex; align-items: flex-end; gap: 3px; height: 100%; width: 100%; justify-content: center; }
        .bar-col { width: 12px; border-radius: 4px 4px 0 0; transition: height 0.4s ease, opacity 0.2s; position: relative; min-height: 2px; }
        .bar-col:hover { opacity: 0.85; }
        .bar-col.masuk { background: #1769aa; }
        .bar-col.keluar { background: #d97706; }
        .bar-col.selesai { background: #16845b; }
        .month-label { font-size: 11px; color: #71849a; margin-top: 8px; font-weight: 600; text-align: center; }

        /* Fixed Sidebar Layout
           Catatan: app.css memberi body.app-layout grid 250px + 1fr. Karena sidebar di sini
           position:fixed (keluar dari alur grid), .main-area akan jatuh ke kolom 250px dan
           menyempit. Maka grid dimatikan dan lebar konten diatur lewat margin-left. */
        body.app-layout { display: block; }
        .sidebar { position: fixed; top: 0; left: 0; bottom: 0; width: 250px; height: 100vh; overflow-y: auto; z-index: 1000; }
        .main-area { margin-left: 250px; min-height: 100vh; min-width: 0; }
        .content { width: 100%; }
        @media(max-width: 900px) {
            .sidebar { position: static; width: 100%; height: auto; }
            .main-area { margin-left: 0; }
        }

        /* Komponen yang dipakai dashboard tetapi tidak ada di app.css */
        .notice { padding: 12px 16px; border-radius: 8px; margin: 14px 0; background: #dcfce7; color: #166534; font-size: 13px; border: 1px solid #bbf7d0; }
        .notice.err { background: #fee2e2; color: #991b1b; border-color: #fecaca; }
        .btn.small { padding: 6px 12px; font-size: 12px; }

        /* Tooltip Hover Batang */
        .bar-col[data-tip]:hover::after {
            content: attr(data-tip); position: absolute; bottom: 100%; left: 50%; transform: translateX(-50%);
            background: #102a43; color: #fff; padding: 4px 7px; border-radius: 5px; font-size: 10px;
            white-space: nowrap; z-index: 10; pointer-events: none; margin-bottom: 4px; box-shadow: 0 2px 6px rgba(0,0,0,0.2);
        }

        /* Filter Toolbar Bar */
        .filter-panel { background: #fff; border: 1px solid var(--line); border-radius: 12px; padding: 14px 18px; margin-bottom: 20px; }
        .filter-form { display: flex; gap: 10px; flex-wrap: wrap; align-items: flex-end; }
        .filter-form label { font-size: 12px; color: #49677f; font-weight: 600; display: block; margin: 0; }
        .filter-form select, .filter-form input { height: 38px; border-radius: 7px; border: 1px solid #d6e0ea; padding: 0 10px; font-size: 12px; background: #fff; margin-top: 4px; }
        .filter-form .ss-wrap { margin-top: 4px; }
        .filter-form .ss-wrap .ss-input { margin-top: 0; }

        /* Tab Switcher Monitoring */
        .monitor-tabs { display: flex; gap: 8px; border-bottom: 1px solid var(--line); padding-bottom: 10px; margin-bottom: 16px; }
        .tab-btn { background: none; border: none; font-size: 13px; font-weight: 700; color: #71849a; cursor: pointer; padding: 6px 12px; border-radius: 6px; }
        .tab-btn.active { background: #102a43; color: #fff; }

        @media(max-width: 992px) {
            .exec-grid { grid-template-columns: repeat(2, 1fr); }
            .bar-col { width: 8px; }
        }
        @media(max-width: 580px) {
            .exec-grid { grid-template-columns: 1fr; }
            .bar-chart-container { height: 160px; }
            .bar-col { width: 5px; }
        }
    </style>
</head>
<body class="app-layout">
    <!-- SIDEBAR UTAMA -->
    <aside class="sidebar">
        <div class="brand light">
            <div class="brand-mark">SB</div>
            <div>
                <b>SIPAS-BANGDA</b>
                <small>Administrasi Persuratan</small>
            </div>
        </div>

        <div class="nav-label">Menu utama</div>
        <a class="nav-link active" href="index.php">▦ &nbsp; Dashboard Eksekutif</a>

        <?php if (has_any_role(['SUPER_ADMIN', 'ADMIN_PERSURATAN'])): ?>
            <div class="nav-item-wrapper" style="margin:2px 0">
                <div class="nav-link" onclick="toggleSmSubmenuIndex()" style="display:flex;align-items:center;justify-content:space-between;cursor:pointer">
                    <span>✉️ &nbsp; Surat Eksternal</span>
                    <span id="smCaretIndex">▶</span>
                </div>
                <div id="smSubmenuIndex" style="display:none;margin:4px 0 6px 14px;padding-left:12px;border-left:2px solid rgba(255,255,255,0.18);flex-direction:column;gap:3px">
                    <a class="nav-link" href="surat_masuk_registrasi.php" style="padding:8px 10px;font-size:12px;color:#b0c4d8">➕ &nbsp; Registrasi Surat Eksternal</a>
                    <a class="nav-link" href="surat_masuk.php" style="padding:8px 10px;font-size:12px;color:#b0c4d8">📋 &nbsp; Daftar Surat Eksternal</a>
                    <a class="nav-link" href="lembar_disposisi.php" style="padding:8px 10px;font-size:12px;color:#b0c4d8">📝 &nbsp; Lembar Disposisi</a>
                </div>
            </div>
            <div class="nav-item-wrapper" style="margin:2px 0">
                <div class="nav-link" onclick="toggleSkSubmenuIndex()" style="display:flex;align-items:center;justify-content:space-between;cursor:pointer">
                    <span>➤ &nbsp; Surat Internal</span>
                    <span id="skCaretIndex">▶</span>
                </div>
                <div id="skSubmenuIndex" style="display:none;margin:4px 0 6px 14px;padding-left:12px;border-left:2px solid rgba(255,255,255,0.18);flex-direction:column;gap:3px">
                    <a class="nav-link" href="surat_keluar_registrasi.php" style="padding:8px 10px;font-size:12px;color:#b0c4d8">➕ &nbsp; Registrasi Surat Internal</a>
                    <a class="nav-link" href="surat_keluar.php" style="padding:8px 10px;font-size:12px;color:#b0c4d8">📋 &nbsp; Daftar Surat Internal</a>
                    <a class="nav-link" href="surat_keluar_riwayat.php" style="padding:8px 10px;font-size:12px;color:#b0c4d8">💬 &nbsp; Riwayat Keterangan Surat Internal</a>
                </div>
            </div>
            <div class="nav-item-wrapper" style="margin:2px 0">
                <div class="nav-link" onclick="toggleMonSubmenuIndex()" style="display:flex;align-items:center;justify-content:space-between;cursor:pointer">
                    <span>◷ &nbsp; Monitoring Surat</span>
                    <span id="monCaretIndex">▶</span>
                </div>
                <div id="monSubmenuIndex" style="display:none;margin:4px 0 6px 14px;padding-left:12px;border-left:2px solid rgba(255,255,255,0.18);flex-direction:column;gap:3px">
                    <a class="nav-link" href="monitoring.php" style="padding:8px 10px;font-size:12px;color:#b0c4d8">📋 &nbsp; Daftar Monitoring Surat</a>
                    <a class="nav-link" href="monitoring_riwayat.php" style="padding:8px 10px;font-size:12px;color:#b0c4d8">📈 &nbsp; Riwayat Perkembangan Surat</a>
                </div>
            </div>
            <a class="nav-link" href="tracking.php" target="_blank" style="color:#38bdf8;font-size:12px">🔍 &nbsp; Halaman Publik Pelacakan ↗</a>
        <?php endif; ?>

        <a class="nav-link" href="arsip.php">▤ &nbsp; Arsip Digital</a>
        <a class="nav-link" href="laporan.php">📊 &nbsp; Laporan & Rekap</a>

        <a class="nav-link" href="notifikasi.php" style="display:flex;align-items:center;justify-content:space-between">
            <span>🔔 &nbsp; Notifikasi & Pengingat</span>
            <?php if ($unreadNotif > 0): ?>
                <span style="background:#bb3b3b;color:#fff;font-size:10px;padding:2px 7px;border-radius:10px;font-weight:700">
                    <?=$unreadNotif?>
                </span>
            <?php endif; ?>
        </a>

        <?php if (has_role('SUPER_ADMIN')): ?>
            <div class="nav-label">Pengawasan & Pengaturan</div>
            <a class="nav-link" href="users.php">♙ &nbsp; Pengaturan Pengguna</a>
            <a class="nav-link" href="master_units.php">⚙ &nbsp; Master Data</a>
            <a class="nav-link" href="backup.php">💾 &nbsp; Cadangan Database</a>
            <a class="nav-link" href="audit.php">🛡️ &nbsp; Audit Trail Sistem</a>
        <?php endif; ?>

        <div class="side-bottom">
            <div class="side-user">
                <div class="avatar"><?=e(strtoupper(substr($displayName, 0, 1)))?></div>
                <div>
                    <b><?=e($displayName)?></b>
                    <small style="color:#a8c4db;display:block;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:160px">
                        <?=e($userRoleDisplay)?>
                    </small>
                </div>
            </div>
            <a class="nav-link" href="logout.php">↪ &nbsp; Keluar</a>
        </div>
    </aside>

    <!-- AREA KONTEN UTAMA -->
    <main class="main-area">
        <header class="topbar">
            <span>SIPAS-BANGDA / <b>Dashboard Eksekutif</b></span>
            <div style="display:flex;align-items:center;gap:18px">
                <a href="notifikasi.php" style="position:relative;display:inline-flex;align-items:center;font-size:16px;text-decoration:none" title="Notifikasi & Pengingat">
                    🔔
                    <?php if ($unreadNotif > 0): ?>
                        <span style="position:absolute;top:-6px;right:-10px;background:#bb3b3b;color:#fff;font-size:10px;padding:1px 5px;border-radius:10px;font-weight:700;line-height:1.2">
                            <?=$unreadNotif?>
                        </span>
                    <?php endif; ?>
                </a>
                <div class="profile">
                    <span class="avatar"><?=e(strtoupper(substr($displayName, 0, 1)))?></span>
                    <div>
                        <b><?=e($displayName)?></b>
                        <small><?=e($userRoleDisplay)?></small>
                    </div>
                </div>
            </div>
        </header>

        <div class="content">
            <!-- HEADER HALAMAN -->
            <div class="page-head">
                <div>
                    <h1>Dashboard Eksekutif Persuratan</h1>
                    <p>Pemantauan terpadu kondisi surat, disposisi, dan kepatuhan tindak lanjut Ditjen Bina Pembangunan Daerah.</p>
                </div>
                <div style="display:flex;gap:10px;align-items:center">
                    <span class="date-pill">📅 <?=e($tanggalHariIni)?></span>
                </div>
            </div>

            <!-- ALERT NOTIFIKASI TENGGAT TERLEWATI -->
            <?php if ($totalTerlambat > 0 || $unreadUrgent > 0): ?>
                <div class="notice err" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:18px">
                    <div>
                        <b>⚠️ Peringatan Kepatuhan:</b> Terdapat <b><?=number_format($totalTerlambat)?></b> tindak lanjut disposisi yang telah melewati batas waktu dan <b><?=number_format($totalDueSoon)?></b> mendekati tenggat.
                    </div>
                    <div style="display:flex;gap:8px">
                        <a href="monitoring.php" class="btn small" style="background:#bb3b3b;color:#fff;text-decoration:none">
                            Buka Monitoring
                        </a>
                        <a href="notifikasi.php?filter=overdue" class="btn small" style="background:#fff;border:1px solid #d6e0ea;color:#bb3b3b;text-decoration:none">
                            Lihat Pengingat
                        </a>
                    </div>
                </div>
            <?php endif; ?>

            <!-- PANEL FILTER DATA (TANGGAL, BULAN, TAHUN, DAN UNIT TUJUAN) -->
            <section class="filter-panel">
                <form method="get" class="filter-form">
                    <label>Periode Waktu
                        <select name="period" id="periodSelect" onchange="toggleCustomDates(this.value)">
                            <option value="bulan_ini" <?=$filterPeriod==='bulan_ini'?'selected':''?>>Bulan Tertentu</option>
                            <option value="hari_ini" <?=$filterPeriod==='hari_ini'?'selected':''?>>Hari Ini</option>
                            <option value="triwulan_ini" <?=$filterPeriod==='triwulan_ini'?'selected':''?>>Triwulan Ini</option>
                            <option value="tahun_ini" <?=$filterPeriod==='tahun_ini'?'selected':''?>>Satu Tahun Penuh</option>
                            <option value="semua" <?=$filterPeriod==='semua'?'selected':''?>>Seluruh Waktu (Kumulatif)</option>
                            <option value="custom" <?=$filterPeriod==='custom'?'selected':''?>>Rentang Kustom</option>
                        </select>
                    </label>

                    <div id="monthWrap" style="display:<?=$filterPeriod==='bulan_ini'?'block':'none'?>">
                        <label>Bulan
                            <select name="month">
                                <?php foreach ($bulanIndo as $num => $nama): ?>
                                    <option value="<?=$num?>" <?=$filterMonth===$num?'selected':''?>><?=$nama?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                    </div>

                    <div id="yearWrap" style="display:<?=in_array($filterPeriod,['bulan_ini','tahun_ini','triwulan_ini'],true)?'block':'none'?>">
                        <label>Tahun
                            <select name="year">
                                <?php for ($y = $currentYear + 1; $y >= $currentYear - 4; $y--): ?>
                                    <option value="<?=$y?>" <?=$filterYear===$y?'selected':''?>><?=$y?></option>
                                <?php endfor; ?>
                            </select>
                        </label>
                    </div>

                    <div id="customDatesWrap" style="display:<?=$filterPeriod==='custom'?'flex':'none'?>;gap:8px">
                        <label>Dari Tanggal
                            <input type="date" name="start_date" value="<?=e($startDate)?>">
                        </label>
                        <label>Sampai Tanggal
                            <input type="date" name="end_date" value="<?=e($endDate)?>">
                        </label>
                    </div>

                    <label style="flex:1;min-width:220px">Unit Tujuan (Eselon I / II)
                        <select name="unit_id">
                            <option value="0">-- Seluruh Unit Ditjen Bangda --</option>
                            <?php foreach ($masterUnits as $mu): ?>
                                <option value="<?=$mu['id']?>" <?=$filterUnitId===(int)$mu['id']?'selected':''?>>
                                    <?=e($mu['unit_name'])?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </label>

                    <div style="display:flex;gap:6px">
                        <button type="submit" class="btn primary" style="height:38px;padding:0 16px;font-size:12px">
                            Terapkan Filter
                        </button>
                        <a href="index.php" class="btn" style="height:38px;padding:0 12px;font-size:12px;background:#f4f7fb;border:1px solid #d6e0ea;color:#66788a;display:inline-flex;align-items:center">
                            Reset
                        </a>
                    </div>
                </form>
                <div style="font-size:11px;color:#71849a;margin-top:8px">
                    Filter aktif: <b><?=e($labelPeriode)?></b> · Data diambil langsung dari basis data aktual SIPAS-BANGDA.
                </div>
            </section>

            <!-- 1. EMPAT KARTU UTAMA (SESUAI RANCANGAN PENGGUNA) -->
            <section class="exec-grid">
                <!-- KARTU 1: SURAT EKSTERNAL -->
                <div class="kpi-card blue">
                    <div class="card-head">
                        <span class="card-title">Surat Eksternal</span>
                        <div class="card-icon">✉️</div>
                    </div>
                    <div class="card-val"><?=number_format($totalSM)?></div>
                    <div class="card-sub">Surat eksternal teregistrasi di ULA</div>
                </div>

                <!-- KARTU 2: SURAT INTERNAL -->
                <div class="kpi-card amber">
                    <div class="card-head">
                        <span class="card-title">Surat Internal</span>
                        <div class="card-icon">➤</div>
                    </div>
                    <div class="card-val"><?=number_format($totalSK)?></div>
                    <div class="card-sub">Nota dinas & surat internal teregistrasi</div>
                </div>

                <!-- KARTU 3: BELUM SELESAI -->
                <div class="kpi-card green">
                    <div class="card-head">
                        <span class="card-title">Belum Selesai</span>
                        <div class="card-icon">⏳</div>
                    </div>
                    <div class="card-val"><?=number_format($totalBelumSelesai)?></div>
                    <div class="card-sub">
                        Sedang dalam proses tindak lanjut unit (Selesai: <b><?=number_format($totalSelesai)?></b> / <?=$ratePenyelesaian?>%)
                    </div>
                </div>

                <!-- KARTU 4: TERLAMBAT -->
                <div class="kpi-card red">
                    <div class="card-head">
                        <span class="card-title">Terlambat</span>
                        <div class="card-icon">🚨</div>
                    </div>
                    <div class="card-val" style="color:#bb3b3b"><?=number_format($totalTerlambat)?></div>
                    <div class="card-sub">
                        Melewati batas waktu penugasan (Tenggat dekat: <b><?=number_format($totalDueSoon)?></b>)
                    </div>
                </div>
            </section>

            <!-- 2. GRAFIK AKTIVITAS PERSURATAN BULANAN (DATA AKTUAL DATABASE) -->
            <section class="chart-box">
                <div class="chart-head">
                    <div>
                        <h3 style="margin:0 0 4px;font-size:16px;color:#102a43">Grafik Aktivitas Persuratan Bulanan</h3>
                        <p class="muted" style="margin:0;font-size:12px">Tren volume surat eksternal, surat internal, dan tindak lanjut selesai sepanjang tahun <b><?=$chartYear?></b>.</p>
                    </div>
                    <div class="chart-legend">
                        <span class="legend-item"><span class="legend-color" style="background:#1769aa"></span> Surat Eksternal</span>
                        <span class="legend-item"><span class="legend-color" style="background:#d97706"></span> Surat Internal</span>
                        <span class="legend-item"><span class="legend-color" style="background:#16845b"></span> Tindak Lanjut Selesai</span>
                    </div>
                </div>

                <!-- Visual Chart Batang Responsive -->
                <div class="bar-chart-container">
                    <?php 
                    foreach ($monthlyStats as $mNum => $mStat): 
                        // Hitung tinggi persentase relatif terhadap nilai maksimum
                        $heightSM = $maxChartVal > 0 ? max(2, round(($mStat['masuk'] / $maxChartVal) * 100)) : 2;
                        $heightSK = $maxChartVal > 0 ? max(2, round(($mStat['keluar'] / $maxChartVal) * 100)) : 2;
                        $heightSl = $maxChartVal > 0 ? max(2, round(($mStat['selesai'] / $maxChartVal) * 100)) : 2;
                    ?>
                        <div class="chart-month-col">
                            <div class="bars-group">
                                <div class="bar-col masuk" style="height:<?=$heightSM?>%" data-tip="Surat Eksternal: <?=$mStat['masuk']?>"></div>
                                <div class="bar-col keluar" style="height:<?=$heightSK?>%" data-tip="Surat Internal: <?=$mStat['keluar']?>"></div>
                                <div class="bar-col selesai" style="height:<?=$heightSl?>%" data-tip="Selesai: <?=$mStat['selesai']?>"></div>
                            </div>
                            <span class="month-label"><?=$mStat['label']?></span>
                        </div>
                    <?php endforeach; ?>
                </div>

                <div style="display:flex;justify-content:space-between;margin-top:10px;font-size:11px;color:#8695a3">
                    <span>* Arahkan kursor pada batang grafik untuk melihat angka riil masing-masing kategori per bulan.</span>
                    <span>Tahun Kalender: <b><?=$chartYear?></b></span>
                </div>
            </section>

            <!-- 3. MONITORING TENGGAT & KINERJA TINDAK LANJUT -->
            <section class="panel pad">
                <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:14px">
                    <div>
                        <h2 style="margin:0 0 3px;font-size:17px">Monitoring Tindak Lanjut & Kinerja Unit</h2>
                        <p class="muted" style="margin:0;font-size:12px">Pemantauan kepatuhan batas waktu dan rekapitulasi penyelesaian disposisi oleh unit Eselon I/II.</p>
                    </div>
                </div>

                <!-- Tab Navigasi Monitoring -->
                <div class="monitor-tabs">
                    <button type="button" class="tab-btn active" onclick="switchMonitorTab('overdue', this)">
                        🚨 Melewati Tenggat (<?=count($overdueList)?>)
                    </button>
                    <button type="button" class="tab-btn" onclick="switchMonitorTab('duesoon', this)">
                        ⏳ Mendekati Tenggat (<?=count($dueSoonList)?>)
                    </button>
                    <button type="button" class="tab-btn" onclick="switchMonitorTab('performance', this)">
                        🏛️ Rekap Kinerja Unit (<?=count($unitPerformance)?>)
                    </button>
                </div>

                <!-- TAB 1: MELEWATI TENGGAT (OVERDUE) -->
                <div id="tab-overdue" class="monitor-tab-content">
                    <div class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>Nomor Agenda & Surat</th>
                                    <th>Perihal Surat</th>
                                    <th>Unit Tujuan</th>
                                    <th>Pemberi Arahan</th>
                                    <th>Batas Waktu</th>
                                    <th>Status Saat Ini</th>
                                    <th>Keterlambatan</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($overdueList)): ?>
                                    <tr>
                                        <td colspan="7" class="empty" style="padding:28px;text-align:center;color:#16845b">
                                            ✓ Tidak ada disposisi yang melewati batas waktu saat ini.
                                        </td>
                                    </tr>
                                <?php else: foreach ($overdueList as $ol): ?>
                                    <tr style="background:#fffafa">
                                        <td>
                                            <b><?=e($ol['nomor_agenda'])?></b>
                                            <small><?=e($ol['nomor_surat'])?></small>
                                        </td>
                                        <td><?=e($ol['perihal'])?></td>
                                        <td><b><?=e($ol['unit_name'])?></b></td>
                                        <td><?=e($ol['nama_pemberi_arahan'])?></td>
                                        <td style="color:#bb3b3b;font-weight:700">
                                            <?=date('d-m-Y', strtotime($ol['batas_waktu']))?>
                                        </td>
                                        <td><span class="status red"><?=e(status_text($ol['status_target']))?></span></td>
                                        <td>
                                            <span class="status red">Terlambat <?=(int)$ol['hari_terlambat']?> hari</span>
                                        </td>
                                    </tr>
                                <?php endforeach; endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- TAB 2: MENDEKATI TENGGAT (DUE SOON) -->
                <div id="tab-duesoon" class="monitor-tab-content" style="display:none">
                    <div class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>Nomor Agenda & Surat</th>
                                    <th>Perihal Surat</th>
                                    <th>Unit Tujuan</th>
                                    <th>Pemberi Arahan</th>
                                    <th>Batas Waktu</th>
                                    <th>Status Saat Ini</th>
                                    <th>Sisa Waktu</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($dueSoonList)): ?>
                                    <tr>
                                        <td colspan="7" class="empty" style="padding:28px;text-align:center">
                                            Tidak ada penugasan yang jatuh tempo dalam 3 hari ke depan.
                                        </td>
                                    </tr>
                                <?php else: foreach ($dueSoonList as $ds): 
                                    $sisa = (int)$ds['sisa_hari'];
                                    $teksSisa = ($sisa === 0) ? 'HARI INI' : ($sisa . ' hari lagi');
                                ?>
                                    <tr>
                                        <td>
                                            <b><?=e($ds['nomor_agenda'])?></b>
                                            <small><?=e($ds['nomor_surat'])?></small>
                                        </td>
                                        <td><?=e($ds['perihal'])?></td>
                                        <td><b><?=e($ds['unit_name'])?></b></td>
                                        <td><?=e($ds['nama_pemberi_arahan'])?></td>
                                        <td style="color:#d97706;font-weight:700">
                                            <?=date('d-m-Y', strtotime($ds['batas_waktu']))?>
                                        </td>
                                        <td><span class="status amber"><?=e(status_text($ds['status_target']))?></span></td>
                                        <td><span class="status amber"><?=$teksSisa?></span></td>
                                    </tr>
                                <?php endforeach; endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- TAB 3: REKAP KINERJA PENYELESAIAN PER UNIT TUJUAN -->
                <div id="tab-performance" class="monitor-tab-content" style="display:none">
                    <div class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>Kode</th>
                                    <th>Unit Kerja Ditjen Bangda (Eselon I / II)</th>
                                    <th>Level</th>
                                    <th style="text-align:center">Total Disposisi</th>
                                    <th style="text-align:center">Selesai</th>
                                    <th style="text-align:center">Dalam Proses</th>
                                    <th style="text-align:center">Terlambat</th>
                                    <th style="min-width:180px">Tingkat Kepatuhan Selesai</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($unitPerformance)): ?>
                                    <tr>
                                        <td colspan="8" class="empty">Tidak ada data unit kerja yang sesuai saringan.</td>
                                    </tr>
                                <?php else: foreach ($unitPerformance as $up): 
                                    $tot = (int)$up['total_disposisi'];
                                    $sel = (int)$up['selesai'];
                                    $pro = (int)$up['dalam_proses'];
                                    $lat = (int)$up['terlambat'];
                                    $rate = ($tot > 0) ? round(($sel / $tot) * 100, 1) : 0;
                                    $barColor = ($rate >= 80) ? '#16845b' : (($rate >= 50) ? '#d97706' : '#bb3b3b');
                                ?>
                                    <tr>
                                        <td><code><?=e($up['unit_code'])?></code></td>
                                        <td><b><?=e($up['unit_name'])?></b></td>
                                        <td><small><?=e($up['level_unit'])?></small></td>
                                        <td style="text-align:center"><b><?=number_format($tot)?></b></td>
                                        <td style="text-align:center;color:#16845b;font-weight:700"><?=number_format($sel)?></td>
                                        <td style="text-align:center;color:#d97706"><?=number_format($pro)?></td>
                                        <td style="text-align:center;color:#bb3b3b;font-weight:700"><?=number_format($lat)?></td>
                                        <td>
                                            <div style="display:flex;align-items:center;gap:8px">
                                                <div style="flex:1;background:#e5ebf1;border-radius:10px;height:8px;overflow:hidden">
                                                    <div style="background:<?=$barColor?>;height:100%;width:<?=$rate?>%"></div>
                                                </div>
                                                <span style="font-size:12px;font-weight:700;color:<?=$barColor?>"><?=$rate?>%</span>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </section>

            <!-- 4. REKAP SURAT EKSTERNAL TERBARU -->
            <section class="panel pad" style="margin-top:22px">
                <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px">
                    <h3 style="margin:0;font-size:15px;color:#102a43">Surat Eksternal Terbaru di ULA</h3>
                    <a href="surat_masuk.php" class="action-link" style="font-size:12px">Lihat Seluruh Surat Eksternal →</a>
                </div>
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Nomor Agenda & Surat</th>
                                <th>Asal Pengirim / Instansi</th>
                                <th>Tanggal Diterima</th>
                                <th>Status Administrasi</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($latestSM)): ?>
                                <tr>
                                    <td colspan="4" class="empty">Belum ada surat eksternal tercatat.</td>
                                </tr>
                            <?php else: foreach ($latestSM as $lsm): ?>
                                <tr>
                                    <td>
                                        <b><?=e($lsm['nomor_agenda'])?></b>
                                        <small><?=e($lsm['perihal'])?></small>
                                    </td>
                                    <td><?=e($lsm['asal_nama'])?></td>
                                    <td><?=date('d M Y, H:i', strtotime($lsm['tanggal_terima']))?></td>
                                    <td><span class="status blue"><?=e(status_text($lsm['status']))?></span></td>
                                </tr>
                            <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>

            <p class="footnote">SIPAS-BANGDA · Dashboard Eksekutif & Monitoring Kinerja ULA · Ditjen Bina Pembangunan Daerah</p>
        </div>
    </main>

    <script>
    function toggleCustomDates(val) {
        document.getElementById('customDatesWrap').style.display = (val === 'custom') ? 'flex' : 'none';
        document.getElementById('monthWrap').style.display = (val === 'bulan_ini') ? 'block' : 'none';
        document.getElementById('yearWrap').style.display = (val === 'bulan_ini' || val === 'tahun_ini' || val === 'triwulan_ini') ? 'block' : 'none';
    }

    function toggleSmSubmenuIndex() {
        const el = document.getElementById('smSubmenuIndex');
        const caret = document.getElementById('smCaretIndex');
        if (el) {
            if (el.style.display === 'none' || el.style.display === '') {
                el.style.display = 'flex';
                if (caret) caret.textContent = '▼';
            } else {
                el.style.display = 'none';
                if (caret) caret.textContent = '▶';
            }
        }
    }

    function toggleSkSubmenuIndex() {
        const el = document.getElementById('skSubmenuIndex');
        const caret = document.getElementById('skCaretIndex');
        if (el) {
            if (el.style.display === 'none' || el.style.display === '') {
                el.style.display = 'flex';
                if (caret) caret.textContent = '▼';
            } else {
                el.style.display = 'none';
                if (caret) caret.textContent = '▶';
            }
        }
    }

    function toggleMonSubmenuIndex() {
        const el = document.getElementById('monSubmenuIndex');
        const caret = document.getElementById('monCaretIndex');
        if (el) {
            if (el.style.display === 'none' || el.style.display === '') {
                el.style.display = 'flex';
                if (caret) caret.textContent = '▼';
            } else {
                el.style.display = 'none';
                if (caret) caret.textContent = '▶';
            }
        }
    }

    function switchMonitorTab(tabKey, btn) {
        document.querySelectorAll('.tab-btn').forEach(b => b.classList.remove('active'));
        document.querySelectorAll('.monitor-tab-content').forEach(c => c.style.display = 'none');
        btn.classList.add('active');
        const target = document.getElementById('tab-' + tabKey);
        if (target) {
            target.style.display = 'block';
        }
    }
    </script>
<script src="assets/searchable-select.js"></script>
</body>
</html>
