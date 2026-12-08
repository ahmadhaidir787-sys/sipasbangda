<?php
declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';

// Format tanggal linimasa dalam bahasa Indonesia; jam hanya ditampilkan bila tercatat (bukan 00:00).
function tl_waktu(string $w): string {
    static $bln = ['', 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
    $t = strtotime($w);
    if (!$t) return '-';
    $out = date('j', $t) . ' ' . $bln[(int)date('n', $t)] . ' ' . date('Y', $t);
    return date('H:i', $t) === '00:00' ? $out : $out . ' – ' . date('H:i', $t) . ' WIB';
}

// Halaman Publik: Pegawai direktorat tidak perlu memiliki akun atau login.
$searchQuery = trim($_GET['q'] ?? '');
$selectedId = (int)($_GET['id'] ?? 0);
$selectedJenis = strtoupper(trim($_GET['jenis'] ?? ''));

$searchResult = null;
$searchMatches = [];
$jenisSurat = '';
$timeline = [];
$lastUpdated = null;

if ($searchQuery !== '') {
    $likeQuery = '%' . $searchQuery . '%';

    // 1. Cari di Surat Masuk (nomor agenda, nomor surat, asal surat, perihal)
    // Naskah bersifat RAHASIA / SANGAT_RAHASIA tidak dipublikasikan ke halaman publik.
    $stSm = $pdo->prepare("
        SELECT id, nomor_agenda, nomor_surat, tanggal_surat, tanggal_terima, asal_nama, perihal, status, updated_at
        FROM surat_masuk
        WHERE COALESCE(sifat_surat, '') NOT IN ('RAHASIA', 'SANGAT_RAHASIA')
          AND (
               nomor_agenda LIKE :q1
            OR nomor_surat LIKE :q2
            OR asal_nama LIKE :q3
            OR perihal LIKE :q4
          )
        ORDER BY (nomor_agenda = :exact1 OR nomor_surat = :exact2) DESC, tanggal_terima DESC, id DESC
        LIMIT 30
    ");
    $stSm->execute([
        ':q1' => $likeQuery,
        ':q2' => $likeQuery,
        ':q3' => $likeQuery,
        ':q4' => $likeQuery,
        ':exact1' => $searchQuery,
        ':exact2' => $searchQuery,
    ]);
    $smRows = $stSm->fetchAll();

    foreach ($smRows as $row) {
        $searchMatches[] = [
            'jenis_key' => 'SURAT_MASUK',
            'id' => (int)$row['id'],
            'jenis' => 'Surat Eksternal',
            'agenda' => $row['nomor_agenda'],
            'nomor_dokumen' => $row['nomor_surat'] ?: '-',
            'tanggal_dokumen' => $row['tanggal_surat'],
            'tanggal_terima' => $row['tanggal_terima'],
            'asal' => $row['asal_nama'] ?: '-',
            'perihal' => $row['perihal'],
            'status' => $row['status'],
            'updated_at' => $row['updated_at'],
            'created_at' => $row['tanggal_terima'],
        ];
    }

    // 2. Cari di Surat Keluar (nomor agenda, nomor nota dinas, nomor surat, tujuan/direktorat, perihal)
    // Naskah bersifat RAHASIA / SANGAT_RAHASIA tidak dipublikasikan ke halaman publik.
    $stSk = $pdo->prepare("
        SELECT sk.id, sk.nomor_agenda, sk.nomor_nota_dinas, sk.nomor_surat, sk.tanggal_nota_dinas, sk.tujuan_nama,
               sk.perihal, sk.status, sk.updated_at, sk.created_at,
               up.unit_name AS nama_direktorat, up.unit_code AS kode_direktorat
        FROM surat_keluar sk
        LEFT JOIN units up ON up.id = sk.unit_pengolah_id
        WHERE COALESCE(sk.sifat_surat, '') NOT IN ('RAHASIA', 'SANGAT_RAHASIA')
          AND (
               sk.nomor_agenda LIKE :q1
            OR sk.nomor_nota_dinas LIKE :q2
            OR sk.nomor_surat LIKE :q3
            OR sk.tujuan_nama LIKE :q4
            OR sk.perihal LIKE :q5
            OR up.unit_name LIKE :q6
            OR up.unit_code LIKE :q7
          )
        ORDER BY (sk.nomor_agenda = :exact1 OR sk.nomor_nota_dinas = :exact2 OR sk.nomor_surat = :exact3) DESC, sk.created_at DESC, sk.id DESC
        LIMIT 30
    ");
    $stSk->execute([
        ':q1' => $likeQuery,
        ':q2' => $likeQuery,
        ':q3' => $likeQuery,
        ':q4' => $likeQuery,
        ':q5' => $likeQuery,
        ':q6' => $likeQuery,
        ':q7' => $likeQuery,
        ':exact1' => $searchQuery,
        ':exact2' => $searchQuery,
        ':exact3' => $searchQuery,
    ]);
    $skRows = $stSk->fetchAll();

    foreach ($skRows as $row) {
        $asalLabel = trim((string)($row['nama_direktorat'] ?? ''));
        if (!empty($row['kode_direktorat'])) {
            $asalLabel .= ($asalLabel !== '' ? ' (' . $row['kode_direktorat'] . ')' : $row['kode_direktorat']);
        }
        if ($asalLabel === '') {
            $asalLabel = $row['tujuan_nama'] ?: '-';
        }

        $searchMatches[] = [
            'jenis_key' => 'SURAT_KELUAR',
            'id' => (int)$row['id'],
            'jenis' => 'Surat Internal / Nota Dinas',
            'agenda' => $row['nomor_agenda'],
            'nomor_dokumen' => $row['nomor_nota_dinas'] ?: ($row['nomor_surat'] ?: '-'),
            'tanggal_dokumen' => $row['tanggal_nota_dinas'],
            'tanggal_terima' => $row['created_at'],
            'asal' => $asalLabel,
            'perihal' => $row['perihal'],
            'status' => $row['status'],
            'updated_at' => $row['updated_at'],
            'created_at' => $row['created_at'],
        ];
    }

    // Tentukan surat yang ditampilkan detail linimasanya
    if (!empty($searchMatches)) {
        $chosen = null;

        if ($selectedId > 0 && in_array($selectedJenis, ['SURAT_MASUK', 'SURAT_KELUAR'], true)) {
            foreach ($searchMatches as $m) {
                if ($m['jenis_key'] === $selectedJenis && $m['id'] === $selectedId) {
                    $chosen = $m;
                    break;
                }
            }
        }

        if ($chosen === null) {
            // Jika ada kecocokan eksak nomor agenda/dokumen, prioritaskan yang pertama
            foreach ($searchMatches as $m) {
                if (
                    strcasecmp((string)$m['agenda'], $searchQuery) === 0
                    || strcasecmp((string)$m['nomor_dokumen'], $searchQuery) === 0
                ) {
                    $chosen = $m;
                    break;
                }
            }
        }

        if ($chosen === null && count($searchMatches) === 1) {
            $chosen = $searchMatches[0];
        }

        if ($chosen !== null) {
            $searchResult = $chosen;
            $jenisSurat = $chosen['jenis_key'];

            if ($jenisSurat === 'SURAT_MASUK') {
                // Linimasa surat eksternal: registrasi -> disposisi pimpinan -> distribusi/konfirmasi unit -> pembaruan status ULA.
                // Hanya proses yang ditampilkan; isi arahan/instruksi pimpinan dan nama pejabat tidak dipublikasikan.
                $smInfo = $pdo->prepare('SELECT nomor_agenda, nomor_agenda_sesditjen, tanggal_terima, created_at FROM surat_masuk WHERE id = ?');
                $smInfo->execute([$chosen['id']]);
                $smRow = $smInfo->fetch() ?: [];

                $tl = [];
                $waktuReg = (string)($smRow['created_at'] ?? '') !== '' ? (string)$smRow['created_at'] : (string)($smRow['tanggal_terima'] ?? '');
                if ($waktuReg !== '') {
                    $tl[] = ['waktu' => $waktuReg, 'ord' => 0, 'tipe' => 'REGISTRASI', 'judul' => 'Surat diterima dan diregistrasi',
                             'catatan' => 'Surat tercatat di ULA dengan Nomor Agenda ' . ($smRow['nomor_agenda'] ?? '-') . '.',
                             'unit_terkait' => null, 'nama_petugas' => null, 'status' => null];
                }

                $pimpinanLabel = [
                    'DIRJEN'         => 'Direktur Jenderal',
                    'SESDITJEN'      => 'Sekretaris Direktorat Jenderal',
                    'KASUBBAG_TUPIM' => 'Kasubbag TU Pimpinan',
                ];
                $metodeLabel = [
                    'SURAT_FISIK' => 'surat fisik', 'APLIKASI_RESMI' => 'aplikasi resmi',
                    'EMAIL_DINAS' => 'email dinas', 'LAINNYA' => 'cara lain',
                ];

                $stD = $pdo->prepare('SELECT id, tingkat_pemberi_arahan, tanggal_disposisi, nomor_agenda_sesditjen FROM disposisi WHERE surat_masuk_id = ? ORDER BY tanggal_disposisi ASC, id ASC');
                $stD->execute([$chosen['id']]);
                $dispRows = $stD->fetchAll();

                $tujuanByDisp = [];
                if ($dispRows) {
                    $ids = implode(',', array_map('intval', array_column($dispRows, 'id')));
                    $rowsT = $pdo->query("
                        SELECT dt.disposisi_id, u.unit_name, dt.tanggal_distribusi, dt.metode_distribusi, dt.tanggal_konfirmasi_terima
                        FROM disposisi_tujuan dt
                        JOIN units u ON u.id = dt.unit_id
                        WHERE dt.disposisi_id IN ($ids)
                        ORDER BY dt.id ASC
                    ")->fetchAll();
                    foreach ($rowsT as $rt) $tujuanByDisp[(int)$rt['disposisi_id']][] = $rt;
                }

                foreach ($dispRows as $dr) {
                    $tingkat = (string)$dr['tingkat_pemberi_arahan'];
                    $label = $pimpinanLabel[$tingkat] ?? 'Pimpinan';
                    $tujuan = $tujuanByDisp[(int)$dr['id']] ?? [];
                    $namaUnit = array_column($tujuan, 'unit_name');
                    $cat = $namaUnit ? 'Diteruskan kepada: ' . implode(', ', $namaUnit) . '.' : 'Disposisi dicatat oleh ULA.';
                    if ($tingkat === 'SESDITJEN' && !empty($dr['nomor_agenda_sesditjen'])) {
                        $cat .= ' No. Agenda Sesditjen: ' . $dr['nomor_agenda_sesditjen'] . '.';
                    }
                    $tl[] = ['waktu' => (string)$dr['tanggal_disposisi'], 'ord' => 1, 'tipe' => 'DISPOSISI', 'judul' => 'Disposisi dari ' . $label,
                             'catatan' => $cat, 'unit_terkait' => null, 'nama_petugas' => null, 'status' => null];

                    foreach ($tujuan as $tj) {
                        if (!empty($tj['tanggal_distribusi'])) {
                            $via = $metodeLabel[(string)$tj['metode_distribusi']] ?? null;
                            $tl[] = ['waktu' => (string)$tj['tanggal_distribusi'], 'ord' => 2, 'tipe' => 'DISTRIBUSI', 'judul' => 'Disposisi didistribusikan',
                                     'catatan' => 'Disposisi dari ' . $label . ' diserahkan ke unit tujuan' . ($via ? ' melalui ' . $via : '') . '.',
                                     'unit_terkait' => $tj['unit_name'], 'nama_petugas' => null, 'status' => null];
                        }
                        if (!empty($tj['tanggal_konfirmasi_terima'])) {
                            $tl[] = ['waktu' => (string)$tj['tanggal_konfirmasi_terima'], 'ord' => 3, 'tipe' => 'TERIMA', 'judul' => 'Unit mengonfirmasi menerima disposisi',
                                     'catatan' => 'Unit tujuan telah menerima disposisi dari ' . $label . '.',
                                     'unit_terkait' => $tj['unit_name'], 'nama_petugas' => null, 'status' => null];
                        }
                    }
                }

                $stTl = $pdo->prepare("
                    SELECT
                        mu.tanggal_informasi AS waktu,
                        mu.status_baru AS status,
                        mu.catatan,
                        u.unit_name AS unit_terkait,
                        usr.name AS nama_petugas
                    FROM monitoring_updates mu
                    JOIN disposisi_tujuan dt ON dt.id = mu.disposisi_tujuan_id
                    JOIN units u ON u.id = dt.unit_id
                    JOIN disposisi d ON d.id = dt.disposisi_id
                    LEFT JOIN users usr ON usr.id = mu.dicatat_oleh
                    WHERE d.surat_masuk_id = ?
                    ORDER BY mu.tanggal_informasi ASC, mu.id ASC
                ");
                $stTl->execute([$chosen['id']]);
                foreach ($stTl->fetchAll() as $mu) {
                    $tl[] = ['waktu' => (string)$mu['waktu'], 'ord' => 4, 'tipe' => 'UPDATE', 'judul' => 'Pembaruan perkembangan',
                             'catatan' => (string)$mu['catatan'], 'unit_terkait' => $mu['unit_terkait'],
                             'nama_petugas' => $mu['nama_petugas'], 'status' => (string)$mu['status']];
                }

                // Urut kronologis; pada waktu yang sama, urutan proses: registrasi, disposisi, distribusi, terima, pembaruan
                usort($tl, static function (array $a, array $b): int {
                    return [strtotime($a['waktu']), $a['ord']] <=> [strtotime($b['waktu']), $b['ord']];
                });
                $timeline = $tl;

                if (!empty($timeline)) {
                    $lastUpdated = end($timeline)['waktu'];
                } else {
                    $lastUpdated = $chosen['updated_at'] ?? $chosen['tanggal_terima'];
                }
            } else {
                // Ambil riwayat perkembangan dari catatan kronologis ULA
                $stTl = $pdo->prepare("
                    SELECT 
                        kh.created_at AS waktu,
                        'PERKEMBANGAN' AS status,
                        kh.keterangan AS catatan,
                        up.unit_name AS unit_terkait,
                        usr.name AS nama_petugas
                    FROM surat_keluar_keterangan_histories kh
                    JOIN surat_keluar sk ON sk.id = kh.surat_keluar_id
                    LEFT JOIN units up ON up.id = sk.unit_pengolah_id
                    LEFT JOIN users usr ON usr.id = kh.created_by
                    WHERE kh.surat_keluar_id = ?
                    ORDER BY kh.created_at ASC, kh.id ASC
                ");
                $stTl->execute([$chosen['id']]);
                $timeline = $stTl->fetchAll();

                if (!empty($timeline)) {
                    $lastUpdated = end($timeline)['waktu'];
                } else {
                    $lastUpdated = $chosen['updated_at'] ?? $chosen['created_at'];
                }
            }
        }
    }
}
?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Monitoring Surat Publik | SIPAS-BANGDA</title>
    <link rel="stylesheet" href="assets/app.css">
    <style>
        body {
            margin: 0;
            background: #f1f5f9;
            font-family: Inter, Segoe UI, Roboto, sans-serif;
            color: #1e293b;
        }
        .public-nav {
            background: #0f2744;
            color: #fff;
            padding: 16px 5vw;
            display: flex;
            justify-content: space-between;
            align-items: center;
            box-shadow: 0 2px 8px rgba(0,0,0,0.15);
        }
        .public-brand {
            display: flex;
            align-items: center;
            gap: 12px;
            color: #fff;
            text-decoration: none;
        }
        .public-badge {
            width: 38px;
            height: 38px;
            background: #2563eb;
            color: #fff;
            border-radius: 9px;
            display: grid;
            place-items: center;
            font-weight: 800;
        }
        .public-container {
            max-width: 900px;
            margin: 36px auto;
            padding: 0 20px;
        }
        .search-card {
            background: #fff;
            border: 1px solid #cbd5e1;
            border-radius: 12px;
            padding: 30px;
            box-shadow: 0 4px 15px rgba(0,0,0,0.04);
            text-align: center;
            margin-bottom: 24px;
        }
        .search-box {
            display: flex;
            gap: 10px;
            max-width: 650px;
            margin: 20px auto 10px;
        }
        .search-input {
            flex: 1;
            padding: 12px 16px;
            border: 2px solid #cbd5e1;
            border-radius: 8px;
            font-size: 15px;
            outline: none;
            transition: border-color 0.2s;
        }
        .search-input:focus {
            border-color: #2563eb;
        }
        .btn-search {
            background: #2563eb;
            color: #fff;
            font-weight: 700;
            padding: 12px 24px;
            border: none;
            border-radius: 8px;
            cursor: pointer;
            font-size: 14px;
        }
        .btn-search:hover {
            background: #1d4ed8;
        }
        .matches-card {
            background: #fff;
            border: 1px solid #cbd5e1;
            border-radius: 12px;
            padding: 20px 24px;
            box-shadow: 0 4px 15px rgba(0,0,0,0.04);
            margin-bottom: 24px;
        }
        .match-item {
            display: block;
            text-decoration: none;
            color: inherit;
            border: 1px solid #e2e8f0;
            border-radius: 8px;
            padding: 12px 16px;
            margin-top: 10px;
            background: #f8fafc;
            transition: border-color 0.15s, background 0.15s;
        }
        .match-item:hover, .match-item.active {
            border-color: #2563eb;
            background: #eff6ff;
        }
        .result-card {
            background: #fff;
            border: 1px solid #cbd5e1;
            border-radius: 12px;
            padding: 24px 28px;
            box-shadow: 0 4px 15px rgba(0,0,0,0.04);
            margin-bottom: 24px;
        }
        .timeline-box {
            display: flex;
            flex-direction: column;
            gap: 14px;
            margin-top: 16px;
        }
        .timeline-item {
            background: #f8fafc;
            border-left: 4px solid #2563eb;
            border-radius: 6px;
            padding: 14px 18px;
            box-shadow: 0 1px 3px rgba(0,0,0,0.03);
            border-top: 1px solid #f1f5f9;
            border-right: 1px solid #f1f5f9;
            border-bottom: 1px solid #f1f5f9;
        }
        .security-badge {
            background: #f0fdf4;
            border: 1px solid #bbf7d0;
            color: #166534;
            padding: 10px 14px;
            border-radius: 8px;
            font-size: 12px;
            margin-top: 24px;
            line-height: 1.5;
        }
    </style>
</head>
<body>

<!-- HEADER LAYANAN PUBLIK -->
<header class="public-nav">
    <a href="tracking.php" class="public-brand">
        <div class="public-badge">SB</div>
        <div>
            <b style="font-size:15px;display:block">SIPAS-BANGDA</b>
            <small style="font-size:10px;color:#94a3b8;text-transform:uppercase">Ditjen Bina Pembangunan Daerah · Kemendagri</small>
        </div>
    </a>
    <div>
        <a href="login.php" style="color:#cbd5e1;text-decoration:none;font-size:12px;font-weight:600;padding:6px 12px;border:1px solid #334155;border-radius:6px">
            Petugas ULA? Masuk →
        </a>
    </div>
</header>

<main class="public-container">
    <!-- FORM PENCARIAN PUBLIK -->
    <div class="search-card">
        <span style="font-size:32px;display:block;margin-bottom:8px">🔍</span>
        <h1 style="margin:0 0 6px;font-size:22px;color:#0f172a">MONITORING SURAT SIPAS-BANGDA</h1>
        <p style="margin:0;font-size:13px;color:#64748b">
            Cari surat berdasarkan nomor agenda, nomor surat/nota dinas, asal/direktorat, atau perihal tanpa perlu login.
        </p>

        <form method="get" action="tracking.php" class="search-box">
            <input type="text" name="q" value="<?=e($searchQuery)?>" class="search-input" placeholder="Ketik no. agenda, no. surat/ND, asal/direktorat, atau perihal..." required autofocus>
            <button type="submit" class="btn-search">Cari Perkembangan Surat</button>
        </form>

        <div style="font-size:11px;color:#94a3b8;margin-top:6px">
            Tips: Anda dapat mengetik sebagian nomor agenda, nomor surat/nota dinas, nama instansi/direktorat, atau kata kunci perihal.
        </div>
    </div>

    <!-- HASIL PENCARIAN PERKEMBANGAN SURAT -->
    <?php if ($searchQuery !== ''): ?>
        <?php if (!empty($searchMatches)): ?>
            <?php if (count($searchMatches) > 1 || $searchResult === null): ?>
                <div class="matches-card">
                    <div style="font-size:14px;font-weight:700;color:#0f172a">
                        Ditemukan <?=count($searchMatches)?> surat untuk kata kunci "<?=e($searchQuery)?>"
                    </div>
                    <div style="font-size:12px;color:#64748b;margin-top:2px">
                        Klik salah satu surat di bawah ini untuk melihat linimasa perkembangan lengkapnya:
                    </div>

                    <?php foreach ($searchMatches as $m):
                        $isSelected = ($searchResult !== null
                            && $searchResult['jenis_key'] === $m['jenis_key']
                            && $searchResult['id'] === $m['id']);
                        $itemUrl = 'tracking.php?' . http_build_query([
                            'q' => $searchQuery,
                            'jenis' => $m['jenis_key'],
                            'id' => $m['id'],
                        ]);
                    ?>
                        <a href="<?=e($itemUrl)?>" class="match-item <?=$isSelected ? 'active' : ''?>">
                            <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px">
                                <div>
                                    <span style="font-size:11px;font-weight:700;padding:2px 7px;border-radius:4px;background:<?=$m['jenis_key']==='SURAT_MASUK'?'#dbeafe':'#dcfce7'?>;color:<?=$m['jenis_key']==='SURAT_MASUK'?'#1e40af':'#166534'?>">
                                        <?=e($m['jenis'])?>
                                    </span>
                                    <span style="font-family:monospace;font-size:14px;font-weight:800;color:#0f172a;margin-left:6px">
                                        <?=e($m['agenda'])?>
                                    </span>
                                    <span style="font-size:12px;color:#64748b;margin-left:8px">
                                        No. Dok: <b><?=e($m['nomor_dokumen'])?></b>
                                    </span>
                                </div>
                                <span class="status blue" style="font-size:11px">
                                    <?=e(status_text($m['status']))?>
                                </span>
                            </div>
                            <div style="font-size:13px;font-weight:600;color:#1e293b;margin-top:6px">
                                <?=e($m['perihal'])?>
                            </div>
                            <div style="font-size:12px;color:#64748b;margin-top:3px">
                                Asal / Unit: <?=e($m['asal'])?>
                            </div>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <?php if ($searchResult): ?>
                <div class="result-card">
                    <div style="display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:10px;margin-bottom:16px;border-bottom:1px solid #e2e8f0;padding-bottom:14px">
                        <div>
                            <span style="font-size:11px;font-weight:700;padding:3px 8px;border-radius:4px;background:<?=$jenisSurat==='SURAT_MASUK'?'#dbeafe':'#dcfce7'?>;color:<?=$jenisSurat==='SURAT_MASUK'?'#1e40af':'#166534'?>">
                                <?=e($searchResult['jenis'])?>
                            </span>
                            <span style="font-family:monospace;font-size:16px;font-weight:800;color:#0f172a;margin-left:8px">
                                <?=e($searchResult['agenda'])?>
                            </span>
                            <h2 style="margin:8px 0 4px;font-size:17px;color:#0f172a">
                                <?=e($searchResult['perihal'])?>
                            </h2>
                        </div>
                        <div style="text-align:right">
                            <span class="status blue" style="font-size:12px;padding:5px 12px">
                                <?=e(status_text($searchResult['status']))?>
                            </span>
                            <?php if ($lastUpdated): ?>
                                <small style="display:block;color:#64748b;margin-top:4px;font-size:11px">
                                    Pembaruan terakhir: <b><?=date('d M Y, H:i', strtotime($lastUpdated))?></b>
                                </small>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- RINGKASAN DATA SURAT -->
                    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:12px;background:#f8fafc;padding:14px;border-radius:8px;border:1px solid #e2e8f0;font-size:13px;margin-bottom:20px">
                        <div>
                            <span style="color:#64748b;display:block;font-size:11px">Asal Surat / Pengirim:</span>
                            <b style="color:#0f172a"><?=e($searchResult['asal'])?></b>
                        </div>
                        <div>
                            <span style="color:#64748b;display:block;font-size:11px">Nomor Dokumen:</span>
                            <b style="color:#0f172a"><?=e($searchResult['nomor_dokumen'])?></b>
                        </div>
                        <div>
                            <span style="color:#64748b;display:block;font-size:11px">Tanggal Dokumen:</span>
                            <b><?= $searchResult['tanggal_dokumen'] ? date('d F Y', strtotime($searchResult['tanggal_dokumen'])) : '-' ?></b>
                        </div>
                        <div>
                            <span style="color:#64748b;display:block;font-size:11px">Tanggal Diterima ULA:</span>
                            <b><?=date('d F Y, H:i', strtotime($searchResult['tanggal_terima']))?></b>
                        </div>
                    </div>

                    <!-- LINIMASA RIWAYAT PERKEMBANGAN SURAT -->
                    <h3 style="margin:20px 0 10px;font-size:15px;color:#0f172a">
                        Linimasa Riwayat Perkembangan Surat:
                    </h3>

                    <?php if (empty($timeline)): ?>
                        <div style="background:#f8fafc;border:1px dashed #cbd5e1;padding:18px;border-radius:8px;text-align:center;color:#64748b;font-size:13px">
                            Surat telah tercatat di ULA dan sedang dalam antrean proses administrasi unit kerja terkait.
                        </div>
                    <?php else: ?>
                        <div class="timeline-box">
                            <?php
                            $tipeStyle = [
                                'REGISTRASI' => ['📥', '#64748b'],
                                'DISPOSISI'  => ['📝', '#7c3aed'],
                                'DISTRIBUSI' => ['📤', '#0284c7'],
                                'TERIMA'     => ['✅', '#16a34a'],
                                'UPDATE'     => ['📈', '#2563eb'],
                            ];
                            ?>
                            <?php foreach ($timeline as $idx => $tItem): ?>
                                <?php [$ikon, $warna] = $tipeStyle[$tItem['tipe'] ?? 'UPDATE'] ?? ['📈', '#2563eb']; ?>
                                <div class="timeline-item" style="border-left-color:<?=$warna?>">
                                    <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;font-size:12px;color:#64748b;margin-bottom:4px">
                                        <b style="color:#0f172a;font-size:13px">
                                            <?=$idx + 1?>. <?=e(tl_waktu((string)$tItem['waktu']))?>
                                        </b>
                                        <?php if (!empty($tItem['unit_terkait'])): ?>
                                            <span style="background:#e2e8f0;padding:2px 8px;border-radius:4px;font-size:11px;color:#334155;font-weight:600">
                                                🏛️ <?=e($tItem['unit_terkait'])?>
                                            </span>
                                        <?php endif; ?>
                                    </div>
                                    <?php if (!empty($tItem['judul'])): ?>
                                        <div style="font-size:13px;font-weight:700;color:<?=$warna?>">
                                            <?=$ikon?> <?=e($tItem['judul'])?>
                                            <?php if (!empty($tItem['status'])): ?>
                                                <span style="font-weight:600;font-size:11px;background:#e0e7ff;color:#3730a3;padding:2px 8px;border-radius:10px;margin-left:6px"><?=e(status_text((string)$tItem['status']))?></span>
                                            <?php endif; ?>
                                        </div>
                                    <?php endif; ?>
                                    <div style="font-size:13px;color:#1e293b;line-height:1.5;white-space:pre-wrap;margin-top:4px">
                                        <?=e($tItem['catatan'])?>
                                    </div>
                                    <?php if (!empty($tItem['nama_petugas'])): ?>
                                        <div style="font-size:11px;color:#94a3b8;margin-top:6px">
                                            Dicatat oleh: <?=e($tItem['nama_petugas'])?> (ULA Ditjen Bangda)
                                        </div>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>

                    <!-- CATATAN KEAMANAN INFORMASI -->
                    <div class="security-badge">
                        🔒 <b>Keamanan Informasi:</b> Halaman publik ini hanya menampilkan perkembangan naskah dinas resmi. Dokumen internal, arahan khusus pimpinan, dan naskah rahasia tidak dipublikasikan ke publik.
                    </div>
                </div>
            <?php endif; ?>
        <?php else: ?>
            <div style="background:#fee2e2;border:1px solid #fecaca;color:#991b1b;padding:20px;border-radius:10px;text-align:center">
                <b style="display:block;font-size:15px;margin-bottom:4px">Surat Tidak Ditemukan</b>
                <span style="font-size:13px">
                    Surat dengan kata kunci "<b><?=e($searchQuery)?></b>" tidak ditemukan pada sistem registrasi ULA SIPAS-BANGDA.
                    Pastikan nomor agenda, nomor dokumen, asal surat, atau kata kunci perihal yang dimasukkan sudah benar.
                </span>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</main>

<footer style="text-align:center;padding:24px;font-size:12px;color:#64748b">
    SIPAS-BANGDA · Layanan Monitoring Perkembangan Surat Ditjen Bina Pembangunan Daerah · Kementerian Dalam Negeri RI
</footer>

</body>
</html>