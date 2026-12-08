<?php
declare(strict_types=1);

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

// Format lembar mengikuti Pimpinan Pemberi Arahan yang dipilih saat registrasi surat:
//   DIRJEN (atau kosong) -> lembar ini | SESDITJEN -> cetak_disposisi_sesditjen.php | KASUBBAG_TUPIM -> cetak_disposisi_tupim.php
// Parameter ?format=dirjen|sesditjen|tupim memaksa format tertentu (dipakai tautan "ganti format").
$format = strtolower((string)($_GET['format'] ?? ''));
if (!in_array($format, ['dirjen', 'sesditjen', 'tupim'], true)) {
    $format = match ((string)($surat['pimpinan_pemberi_arahan'] ?? '')) {
        'SESDITJEN'      => 'sesditjen',
        'KASUBBAG_TUPIM' => 'tupim',
        default          => 'dirjen',
    };
}
if ($format !== 'dirjen') {
    header('Location: cetak_disposisi_' . $format . '.php?id=' . $smId);
    exit;
}

$stDisp = $pdo->prepare("SELECT d.* FROM disposisi d WHERE d.surat_masuk_id = ? ORDER BY d.tanggal_disposisi ASC, d.id ASC");
$stDisp->execute([$smId]);
$disposisiList = $stDisp->fetchAll();

// Unit tujuan (gabungan seluruh disposisi surat ini)
$targetCodes = [];
$targetNames = [];
if (!empty($disposisiList)) {
    $inClause = implode(',', array_map('intval', array_column($disposisiList, 'id')));
    $rows = $pdo->query("SELECT DISTINCT u.unit_code, u.unit_name FROM disposisi_tujuan dt JOIN units u ON u.id = dt.unit_id WHERE dt.disposisi_id IN ($inClause)")->fetchAll();
    foreach ($rows as $r) { $targetCodes[] = $r['unit_code']; $targetNames[$r['unit_code']] = $r['unit_name']; }
}

// Pejabat tingkat Bagian/Subbagian: Kabag diisi pada baris "Kabag ....", lainnya baris tersendiri
$kabagNames = [];
$extraRows = [];
foreach ($targetNames as $code => $name) {
    if (str_starts_with($code, 'KABAG_')) {
        if ($code !== 'KABAG_LAINNYA') $kabagNames[] = trim(preg_replace('/^Kepala Bagian\s+/u', '', $name));
    } elseif ($code === 'KOOR_PUU' || str_starts_with($code, 'KASUBBAG_TU_')) {
        $extraRows[] = $name;
    }
}
$kabagOn = (bool)array_filter(array_keys($targetNames), static fn($c) => str_starts_with($c, 'KABAG_'));

// Daftar "Diteruskan kepada" sesuai format baku (kode unit => label)
$teruskan = [
    'BANGDA_SESDITJEN' => 'Sekretaris Direktorat Jenderal',
    'BANGDA_PEIPD'     => 'Dir. Perenc, Evaluasi & Informasi Bangda',
    'BANGDA_SUPD 1'    => 'Dir. Sinkronisasi Urusan Pemda I',
    'BANGDA_SUPD 2'    => 'Dir. Sinkronisasi Urusan Pemda II',
    'BANGDA_SUPD 3'    => 'Dir. Sinkronisasi Urusan Pemda III',
    'BANGDA_SUPD 4'    => 'Dir. Sinkronisasi Urusan Pemda IV',
];

// Arahan Lanjut sesuai format baku (harus sama persis dengan opsi di lembar_disposisi.php)
$arahanPrioritas = ['Sangat Segera', 'Segera'];
$arahanLanjut = [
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
    'Edarkan / File / Simpan',
];

// Ekstrak centang arahan & teks catatan dari kolom instruksi
$checked = [];
$catatanParts = [];
$namaPimpinan = '';
foreach ($disposisiList as $d) {
    $ins = (string)$d['instruksi'];
    if (preg_match('/^Petunjuk Checklist:\n((?:- .*(?:\n|$))+)/u', $ins, $m)) {
        foreach (preg_split('/\n/', trim($m[1])) as $line) {
            $checked[] = trim(substr($line, 2));
        }
        $ins = trim(substr($ins, strlen($m[0])));
    }
    $ins = preg_replace('/^(Arahan Pimpinan|Instruksi\/Tindak Lanjut):\n/mu', '', $ins);
    $ins = preg_replace('/^Catatan Tambahan:\n/mu', '', (string)$ins);
    if (trim((string)$ins) !== '') $catatanParts[] = trim((string)$ins);
    if (!empty($d['nama_pemberi_arahan'])) $namaPimpinan = (string)$d['nama_pemberi_arahan'];
}
$hasTupim = (bool)array_filter($disposisiList, static fn($d) => ($d['tingkat_pemberi_arahan'] ?? '') === 'KASUBBAG_TUPIM');
$noAgendaSesditjen = '';
foreach ($disposisiList as $d) {
    if (!empty($d['nomor_agenda_sesditjen'])) $noAgendaSesditjen = (string)$d['nomor_agenda_sesditjen'];
}
$catatan = implode("\n\n", $catatanParts);
if ($namaPimpinan === '') $namaPimpinan = 'Dr. Ir. Restuardy Daud, M.Sc., CGRE';

$bulan = ['', 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
$tgl = static function (?string $d) use ($bulan): string {
    if (!$d) return '-';
    $t = strtotime($d);
    return $t ? date('j', $t) . ' ' . $bulan[(int)date('n', $t)] . ' ' . date('Y', $t) : '-';
};

$sifat = (string)$surat['sifat_surat'];
$sifatChecked = [
    'Sangat Segera' => in_array('Sangat Segera', $checked, true),
    'Segera'        => in_array('Segera', $checked, true),
    'Penting'       => $sifat === 'PENTING',
    'Pribadi'       => false,
    'Rahasia'       => in_array($sifat, ['RAHASIA', 'SANGAT_RAHASIA'], true),
];

$box = static fn(bool $on): string => '<span class="cb">' . ($on ? '&#10003;' : '') . '</span>';
$title = 'Lembar Disposisi ' . $surat['nomor_agenda'];
?>
<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<title><?=e($title)?></title>
<style>
    @page { size: 165mm 215mm; margin: 7mm; } /* 16,5 cm x 21,5 cm */
    * { box-sizing: border-box; }
    body { font-family: Arial, Helvetica, sans-serif; font-size: 9.5pt; color: #000; background: #f1f5f9; margin: 0; padding: 20px; }
    .action-bar { max-width: 151mm; margin: 0 auto 14px; display: flex; justify-content: space-between; gap: 8px; }
    .btn { padding: 8px 16px; border-radius: 6px; font-weight: 700; font-size: 13px; text-decoration: none; cursor: pointer; border: 1px solid #cbd5e1; background: #fff; color: #334155; }
    .btn.primary { background: #2563eb; border-color: #2563eb; color: #fff; }
    .sheet { width: 151mm; max-width: 100%; margin: 0 auto; background: #fff; padding: 0; }
    .kop { text-align: center; font-weight: 700; line-height: 1.2; font-size: 10.5pt; }
    .kop img { height: 56px; display: block; margin: 0 auto 4px; }
    table.box { width: 100%; border-collapse: collapse; border: 3px solid #000; margin-top: 4px; }
    table.box td { vertical-align: top; padding: 4px 6px; font-size: 9.5pt; }
    .judul { text-align: center; font-weight: 700; font-size: 12pt; border-bottom: 2px solid #000; padding: 2px 0 !important; }
    .r-top td { border-bottom: 2px solid #000; }
    .r-top td.l { width: 52%; border-right: 2px solid #000; }
    .r-top p { margin: 0 0 3px; }
    .r-hal td { border-bottom: 2px solid #000; }
    .r-mid td { border-bottom: 2px solid #000; padding-top: 4px; }
    .r-mid td.l { width: 50%; }
    .item { display: flex; align-items: flex-start; gap: 8px; margin: 0 0 4px; font-size: 9pt; line-height: 1.15; }
    .item.sub { padding-left: 60px; }
    .item.cont { padding-left: 22px; margin-top: -2px; }
    .cb { flex: none; display: inline-block; width: 12px; height: 12px; border: 1.3px solid #000; border-radius: 2px; text-align: center; font-size: 10px; line-height: 10px; font-weight: 700; margin-top: 1px; }
    .sifat { font-weight: 700; font-size: 9.5pt; }
    .sifat .cb { margin: 0 3px 0 6px; vertical-align: middle; }
    .catatan { height: 150px; position: relative; }
    .catatan .teks { white-space: pre-wrap; font-size: 9pt; margin-top: 3px; max-height: 105px; overflow: hidden; }
    .nama { position: absolute; right: 6px; bottom: 3px; font-size: 9.5pt; }
    @media print {
        body { background: #fff; padding: 0; }
        .action-bar { display: none !important; }
        .sheet { width: 100%; max-width: 100%; padding: 0; }
        .cb, table.box { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    }
</style>
</head>
<body>
<div class="action-bar">
    <a class="btn" href="lembar_disposisi.php?surat_masuk_id=<?=$surat['id']?>">&larr; Kembali / Edit Disposisi</a>
    <span>
        <a class="btn" href="cetak_disposisi_sesditjen.php?id=<?=$surat['id']?>">Format Sesditjen</a>
        <a class="btn" href="cetak_disposisi_tupim.php?id=<?=$surat['id']?>">Format Kasubbag TU Pimpinan &rarr;</a>
    </span>
    <button type="button" class="btn primary" onclick="window.print()">Cetak Lembar Disposisi</button>
</div>

<div class="sheet">
    <div class="kop">
        <img src="assets/garuda.png" alt="" onerror="this.style.display='none'">
        KEMENTERIAN DALAM NEGERI<br>REPUBLIK INDONESIA<br>DIREKTUR JENDERAL BINA PEMBANGUNAN DAERAH
    </div>

    <table class="box">
        <tr><td colspan="2" class="judul">LEMBAR DISPOSISI</td></tr>

        <tr class="r-top">
            <td class="l">
                <p><b>Surat dari</b> : <?=e($surat['asal_nama'])?></p>
                <p><b>No. Surat</b> : <?=e($surat['nomor_surat'])?></p>
                <p><b>Tgl. Surat</b> : <?=e($tgl($surat['tanggal_surat']))?></p>
            </td>
            <td>
                <p><b>Diterima tgl</b>. : <?=e($tgl($surat['tanggal_terima']))?></p>
                <p><b>No. Agenda</b> : <?=e($surat['nomor_agenda'])?></p>
                <?php if ($noAgendaSesditjen !== ''): ?>
                    <p><b>No. Agenda Sesditjen</b> : <?=e($noAgendaSesditjen)?></p>
                <?php endif; ?>
                <div class="sifat">Sifat :
                    <?=$box($sifatChecked['Sangat Segera'])?>Sangat Segera
                    <?=$box($sifatChecked['Segera'])?>Segera<br>
                    <?=$box($sifatChecked['Penting'])?>Penting
                    <?=$box($sifatChecked['Pribadi'])?>Pribadi
                    <?=$box($sifatChecked['Rahasia'])?>Rahasia
                </div>
            </td>
        </tr>

        <tr class="r-hal">
            <td colspan="2"><i><b>Hal</b></i> : <?=e($surat['perihal'])?></td>
        </tr>

        <tr class="r-mid">
            <td class="l">
                <b>Diteruskan kepada Yth. Sdr. :</b>
                <div style="height:8px"></div>
                <?php foreach ($teruskan as $code => $label): ?>
                    <div class="item"><?=$box(in_array($code, $targetCodes, true))?><span><?=e($label)?></span></div>
                <?php endforeach; ?>
                <div class="item"><?=$box($kabagOn)?><span>Kabag <?=$kabagNames ? e(implode(', ', $kabagNames)) : '..................................................'?></span></div>
                <?php foreach ($extraRows as $exName): ?>
                    <div class="item"><?=$box(true)?><span><?=e($exName)?></span></div>
                <?php endforeach; ?>
                <div class="item"><?=$box(false)?><span>Kasubdit .............................................</span></div>
                <div class="item"><?=$box(false)?><span>Kasubag TU Pimpinan</span></div>
                <div class="item"><?=$box(false)?><span>............................................................</span></div>
            </td>
            <td>
                <b>Arahan Lanjut</b> :
                <div style="height:8px"></div>
                <?php foreach ($arahanPrioritas as $a): ?>
                    <div class="item sub"><?=$box(in_array($a, $checked, true))?><span><?=e($a)?></span></div>
                <?php endforeach; ?>
                <?php foreach ($arahanLanjut as $a): ?>
                    <?php if ($a === 'Dampingi / Wakili / Tugaskan yang Kompeten dan Laporkan'): ?>
                        <div class="item"><?=$box(in_array($a, $checked, true))?><span>Dampingi / Wakili / Tugaskan yang</span></div>
                        <div class="item cont"><span>Kompeten dan Laporkan</span></div>
                    <?php else: ?>
                        <div class="item"><?=$box(in_array($a, $checked, true))?><span><?=e($a)?></span></div>
                    <?php endif; ?>
                <?php endforeach; ?>
            </td>
        </tr>

        <tr>
            <td colspan="2" class="catatan">
                <i><b><u>Catatan</u></b></i> :
                <?php if ($catatan !== ''): ?><div class="teks"><?=e($catatan)?></div><?php endif; ?>
                <div class="nama"><?=e($namaPimpinan)?></div>
            </td>
        </tr>
    </table>
</div>
</body>
</html>
