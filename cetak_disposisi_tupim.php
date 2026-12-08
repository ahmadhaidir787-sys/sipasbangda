<?php
declare(strict_types=1);

// Lembar Disposisi Kasubbag TU Pimpinan (format A4 portrait, dengan No. Agenda)
require __DIR__ . '/includes/bootstrap.php';
require_login();
require_role_any(['SUPER_ADMIN', 'ADMIN_PERSURATAN']);

$smId = (int)($_GET['id'] ?? 0);
if ($smId <= 0) {
    http_response_code(400);
    exit('Parameter surat eksternal tidak valid.');
}

$stSm = $pdo->prepare("SELECT sm.* FROM surat_masuk sm WHERE sm.id = ?");
$stSm->execute([$smId]);
$surat = $stSm->fetch();
if (!$surat) {
    http_response_code(404);
    exit('Surat eksternal tidak ditemukan.');
}

// Hanya disposisi yang diberikan oleh Kasubbag TU Pimpinan
$stDisp = $pdo->prepare("SELECT d.* FROM disposisi d WHERE d.surat_masuk_id = ? AND d.tingkat_pemberi_arahan = 'KASUBBAG_TUPIM' ORDER BY d.tanggal_disposisi ASC, d.id ASC");
$stDisp->execute([$smId]);
$disposisiList = $stDisp->fetchAll();

// Unit tujuan
$targetCodes = [];
$targetNames = [];
if (!empty($disposisiList)) {
    $inClause = implode(',', array_map('intval', array_column($disposisiList, 'id')));
    $rows = $pdo->query("SELECT DISTINCT u.unit_code, u.unit_name FROM disposisi_tujuan dt JOIN units u ON u.id = dt.unit_id WHERE dt.disposisi_id IN ($inClause)")->fetchAll();
    foreach ($rows as $r) { $targetCodes[] = $r['unit_code']; $targetNames[$r['unit_code']] = $r['unit_name']; }
}

$kabagNames = [];
foreach ($targetNames as $code => $name) {
    if (str_starts_with($code, 'KABAG_') && $code !== 'KABAG_LAINNYA') {
        $kabagNames[] = trim(preg_replace('/^Kepala Bagian\s+/u', '', $name));
    }
}
$kabagOn = (bool)array_filter($targetCodes, static fn($c) => str_starts_with($c, 'KABAG_'));

$kasubbagRows = [
    'KASUBBAG_TU_PEIPD' => 'Kasubbag TU Dit. PEIPD',
    'KASUBBAG_TU_SUPD1' => 'Kasubbag TU Dit. SUPD I',
    'KASUBBAG_TU_SUPD2' => 'Kasubbag TU Dit. SUPD II',
    'KASUBBAG_TU_SUPD3' => 'Kasubbag TU Dit. SUPD III',
    'KASUBBAG_TU_SUPD4' => 'Kasubbag TU Dit. SUPD IV',
];

// Catatan: pilihan checklist di form disposisi dipetakan ke baris "Mohon ..." pada lembar ini
$catatanRows = [
    'Mohon Tanggapan dan Saran'        => ['Buat Tanggapan dan Saran'],
    'Mohon Proses Lebih Lanjut'        => ['Proses lebih lanjut sesuai ketentuan'],
    'Mohon Koordinasikan / Konfirmasikan' => ['Koordinasikan / Konfirmasikan'],
    'Mohon Laporkan Pimpinan'          => ['Telaah dan Laporkan'],
    'Mohon Siapkan bahan'              => ['Siapkan Bahan'],
];

$checked = [];
$catatanParts = [];
$noAgenda = (string)$surat['nomor_agenda']; // nomor agenda surat masuk (otomatis saat registrasi)
$namaPejabat = '';
foreach ($disposisiList as $d) {
    $ins = (string)$d['instruksi'];
    if (preg_match('/^Petunjuk Checklist:\n((?:- .*(?:\n|$))+)/u', $ins, $m)) {
        foreach (preg_split('/\n/', trim($m[1])) as $line) $checked[] = trim(substr($line, 2));
        $ins = trim(substr($ins, strlen($m[0])));
    }
    $ins = preg_replace('/^(Arahan Pimpinan|Instruksi\/Tindak Lanjut|Catatan Tambahan):\n/mu', '', (string)$ins);
    if (trim((string)$ins) !== '') $catatanParts[] = trim((string)$ins);
    if (!empty($d['nama_pemberi_arahan'])) $namaPejabat = (string)$d['nama_pemberi_arahan'];
}
$catatanLain = implode("\n\n", $catatanParts);
if ($namaPejabat === '') $namaPejabat = 'Hasan Basri, S.STP, M.Tr.I.P';

$bulan = ['', 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
$tgl = static function (?string $d) use ($bulan): string {
    $t = $d ? strtotime($d) : false;
    return $t ? date('j', $t) . ' ' . $bulan[(int)date('n', $t)] . ' ' . date('Y', $t) : '-';
};
$box = static fn(bool $on): string => '<span class="cb">' . ($on ? '&#10003;' : '') . '</span>';
$title = 'Disposisi Kasubbag TU Pimpinan ' . $noAgenda;
?>
<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<title><?=e($title)?></title>
<style>
    @page { size: 165mm 215mm; margin: 9mm; } /* 16,5 cm x 21,5 cm */
    * { box-sizing: border-box; }
    body { font-family: Arial, Helvetica, sans-serif; font-size: 9.5pt; color: #000; background: #f1f5f9; margin: 0; padding: 20px; }
    .action-bar { max-width: 165mm; margin: 0 auto 14px; display: flex; justify-content: space-between; gap: 8px; }
    .btn { padding: 8px 16px; border-radius: 6px; font-weight: 700; font-size: 13px; text-decoration: none; cursor: pointer; border: 1px solid #cbd5e1; background: #fff; color: #334155; }
    .btn.primary { background: #2563eb; border-color: #2563eb; color: #fff; }
    .sheet { width: 165mm; max-width: 100%; margin: 0 auto; background: #fff; padding: 9mm; }
    .kop { text-align: center; font-weight: 700; font-size: 12pt; line-height: 1.3; margin-bottom: 14px; }
    table.info { border-collapse: collapse; width: 100%; margin-bottom: 12px; }
    table.info td { padding: 2px 0; vertical-align: top; }
    table.info td.k { width: 78px; }
    table.info td.s { width: 22px; text-align: center; }
    .item { display: flex; align-items: center; gap: 9px; margin: 0 0 5px; }
    .cb { flex: none; display: inline-block; width: 13px; height: 13px; border: 1.4px solid #000; border-radius: 2px; text-align: center; font-size: 11px; line-height: 11px; font-weight: 700; }
    h4 { margin: 12px 0 6px; font-size: 9.5pt; }
    .teks { white-space: pre-wrap; margin: 2px 0 6px 22px; }
    .ttd { margin: 16px 0 0 50%; }
    .ttd .nama { margin-top: 48px; }
    @media print {
        body { background: #fff; padding: 0; }
        .action-bar { display: none !important; }
        .sheet { width: 100%; max-width: 100%; padding: 0; }
        .cb { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    }
</style>
</head>
<body>
<div class="action-bar">
    <a class="btn" href="lembar_disposisi.php?surat_masuk_id=<?=$surat['id']?>">&larr; Kembali / Edit Disposisi</a>
    <a class="btn" href="cetak_disposisi.php?id=<?=$surat['id']?>&format=dirjen">&larr; Format Dirjen</a>
    <button type="button" class="btn primary" onclick="window.print()">Cetak Lembar Disposisi TU Pimpinan</button>
</div>

<div class="sheet">
    <div class="kop">KASUBBAG TU PIMPINAN<br>DITJEN BINA PEMBANGUNAN DAERAH</div>

    <table class="info">
        <tr><td class="k">Surat Dari</td><td class="s">:</td><td><?=e($surat['asal_nama'])?></td></tr>
        <tr><td class="k">Nomor</td><td class="s">:</td><td><?=e($surat['nomor_surat'])?></td></tr>
        <tr><td class="k">Tanggal</td><td class="s">:</td><td><?=e($tgl($surat['tanggal_surat']))?></td></tr>
        <tr><td class="k">No. Agenda</td><td class="s">:</td><td><?=e($noAgenda !== '' ? $noAgenda : '-')?></td></tr>
        <tr><td class="k">Hal</td><td class="s">:</td><td><?=e($surat['perihal'])?></td></tr>
    </table>

    <div style="margin-bottom:12px">Sesuai Petunjuk Bapak Dirjen Diteruskan Kepada Yth:</div>
    <div class="item"><?=$box($kabagOn)?><span>Bapak/Ibu Kabag <?=$kabagNames ? e(implode(', ', $kabagNames)) : '..............'?></span></div>
    <?php foreach ($kasubbagRows as $code => $label): ?>
        <div class="item"><?=$box(in_array($code, $targetCodes, true))?><span><?=e($label)?></span></div>
    <?php endforeach; ?>

    <h4>Catatan :</h4>
    <?php foreach ($catatanRows as $label => $opts): ?>
        <div class="item"><?=$box((bool)array_intersect($opts, $checked))?><span><?=e($label)?></span></div>
    <?php endforeach; ?>
    <div class="item"><?=$box($catatanLain !== '')?><span><?=$catatanLain === '' ? '.......' : ''?></span></div>
    <?php if ($catatanLain !== ''): ?><div class="teks"><?=e($catatanLain)?></div><?php endif; ?>

    <div class="ttd">
        Kasubbag TU Pimpinan
        <div class="nama"><?=e($namaPejabat)?></div>
    </div>
</div>
</body>
</html>
