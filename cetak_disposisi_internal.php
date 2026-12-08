<?php
declare(strict_types=1);

// Lembar Disposisi Surat Internal (Nota Dinas) - tampil bila status naskah = DISPOSISI.
// Memakai format lembar Sekretaris Ditjen (sama dengan cetak_disposisi_sesditjen.php); No. Disposisi otomatis (0001/SET/<singkatan unit>/2026).
// Kolom "Diteruskan kepada", "Arahan" dan "Catatan" dikosongkan untuk diisi pimpinan saat disposisi.
require __DIR__ . '/includes/bootstrap.php';
require_login();

$skId = (int)($_GET['id'] ?? 0);
if ($skId <= 0) {
    http_response_code(400);
    exit('Parameter surat internal tidak valid.');
}

$st = $pdo->prepare("
    SELECT sk.*, up.unit_name AS nama_unit_pengolah, up.unit_code AS kode_unit_pengolah
    FROM surat_keluar sk
    LEFT JOIN units up ON up.id = sk.unit_pengolah_id
    WHERE sk.id = ?
");
$st->execute([$skId]);
$sk = $st->fetch();
if (!$sk) {
    http_response_code(404);
    exit('Surat internal tidak ditemukan.');
}
if (is_operator_unit() && (int)$sk['unit_pengolah_id'] !== user_unit_id()) {
    http_response_code(403);
    exit('Akses ditolak. Anda hanya dapat mencetak lembar disposisi milik unit Anda sendiri.');
}

// Lembar hanya tersedia saat status naskah Disposisi dan nomor disposisi sudah terbentuk
if ($sk['status'] !== 'DISPOSISI' || trim((string)($sk['nomor_disposisi'] ?? '')) === '') {
    http_response_code(409);
    exit('Lembar disposisi hanya tersedia untuk surat internal berstatus Disposisi. Ubah status naskah menjadi Disposisi terlebih dahulu.');
}

// Tanggal diterima = saat status naskah menjadi Disposisi (riwayat status); bila tidak ada, tanggal surat dicatat
$stH = $pdo->prepare("SELECT MAX(changed_at) FROM surat_keluar_status_histories WHERE surat_keluar_id = ? AND status_baru = 'DISPOSISI'");
$stH->execute([$skId]);
$tglDiterima = (string)($stH->fetchColumn() ?: $sk['created_at']);

$nomorSurat = (string)($sk['nomor_nota_dinas'] ?: ($sk['nomor_surat'] ?: ''));
$tglSurat   = (string)($sk['tanggal_nota_dinas'] ?: ($sk['tanggal_surat'] ?: ''));
$suratDari  = (string)($sk['nama_unit_pengolah'] ?? 'Ditjen Bina Bangda');

$bulan = ['', 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
$tgl = static function (?string $d) use ($bulan): string {
    $t = $d ? strtotime($d) : false;
    return $t ? date('j', $t) . ' ' . $bulan[(int)date('n', $t)] . ' ' . date('Y', $t) : '-';
};

// Isian "Diteruskan kepada" dan "Arahan" sesuai lembar Sesditjen; dikosongkan untuk diisi pimpinan
$teruskan = ['KABAG PERENCANAAN', 'KABAG KEUANGAN', 'KOORDINATOR PADA BAG. PUU', 'KABAG UMUM'];
$arahan = [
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

$sifat = (string)$sk['sifat_surat'];
$sifatChecked = [
    'Sangat Segera' => false,
    'Segera'        => false,
    'Penting'       => $sifat === 'PENTING',
    'Pribadi'       => false,
    'Rahasia'       => in_array($sifat, ['RAHASIA', 'SANGAT_RAHASIA'], true),
];

$box = static fn(bool $on): string => '<span class="cb">' . ($on ? '&#10003;' : '') . '</span>';
$title = 'Lembar Disposisi ' . $sk['nomor_disposisi'];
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
    .action-bar { max-width: 151mm; margin: 0 auto 14px; display: flex; justify-content: space-between; gap: 8px; flex-wrap: wrap; }
    .btn { padding: 8px 16px; border-radius: 6px; font-weight: 700; font-size: 13px; text-decoration: none; cursor: pointer; border: 1px solid #cbd5e1; background: #fff; color: #334155; }
    .btn.primary { background: #2563eb; border-color: #2563eb; color: #fff; }
    .sheet { width: 151mm; max-width: 100%; margin: 0 auto; background: #fff; padding: 0; }
    .kop { display: flex; align-items: center; gap: 10px; margin-bottom: 6px; }
    .kop img { height: 62px; width: auto; flex: none; }
    .kop .teks-kop { flex: 1; text-align: center; font-weight: 700; line-height: 1.2; font-size: 10.5pt; padding-right: 40px; }
    table.box { width: 100%; border-collapse: collapse; border: 3px solid #000; }
    table.box td { vertical-align: top; padding: 4px 6px; font-size: 9.5pt; }
    .judul { text-align: center; font-weight: 700; font-size: 12pt; border-bottom: 2px solid #000; padding: 2px 0 !important; }
    .r-top td { border-bottom: 2px solid #000; }
    .r-top td.l { width: 52%; border-right: 2px solid #000; }
    .r-top p { margin: 0 0 4px; }
    .r-top .gap { height: 16px; }
    .r-hal td { border-bottom: 2px solid #000; height: 60px; }
    .r-mid td { border-bottom: 2px solid #000; padding-top: 4px; }
    .r-mid td.l { width: 46%; border-right: 0; }
    .item { display: flex; align-items: flex-start; gap: 8px; margin: 0 0 5px; font-size: 9pt; line-height: 1.15; }
    .cb { flex: none; display: inline-block; width: 12px; height: 12px; border: 1.3px solid #000; border-radius: 2px; text-align: center; font-size: 10px; line-height: 10px; font-weight: 700; margin-top: 1px; }
    .sifat { font-size: 9.5pt; }
    .sifat .cb { margin: 0 3px 0 4px; vertical-align: middle; }
    .catatan { height: 165px; position: relative; }
    .catatan .tgl { position: absolute; right: 12px; top: 4px; font-size: 9.5pt; }
    .catatan .teks { white-space: pre-wrap; font-size: 9pt; margin-top: 3px; max-width: 70%; max-height: 105px; overflow: hidden; }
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
    <a class="btn" href="surat_keluar.php">&larr; Kembali ke Surat Internal</a>
    <button type="button" class="btn primary" onclick="window.print()">Cetak Lembar Disposisi</button>
</div>

<div class="sheet">
    <div class="kop">
        <img src="assets/logo_kemendagri.png" alt="" onerror="this.style.display='none'">
        <div class="teks-kop">
            KEMENTERIAN DALAM NEGERI<br>REPUBLIK INDONESIA<br>DIREKTORAT JENDERAL BINA PEMBANGUNAN DAERAH<br>SEKRETARIS DIREKTORAT JENDERAL
        </div>
    </div>

    <table class="box">
        <tr><td colspan="2" class="judul">LEMBAR DISPOSISI</td></tr>

        <tr class="r-top">
            <td class="l">
                <p>Surat dari &nbsp;: <?=e($suratDari)?></p>
                <div class="gap"></div>
                <p>No. Surat &nbsp;: <?=e($nomorSurat !== '' ? $nomorSurat : '-')?></p>
                <p>Tgl. Surat &nbsp;: <?=e($tgl($tglSurat))?></p>
            </td>
            <td>
                <p>Diterima tgl &nbsp;: <?=e($tgl($tglDiterima))?></p>
                <p>Waktu &nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;:</p>
                <p>No. Disposisi &nbsp;: <b><?=e($sk['nomor_disposisi'])?></b></p>
                <div class="sifat">Sifat :
                    <?=$box($sifatChecked['Sangat Segera'])?>Sangat Segera
                    <?=$box($sifatChecked['Segera'])?>Segera<br>
                    <span style="display:inline-block;width:46px"></span>
                    <?=$box($sifatChecked['Penting'])?>Penting
                    <?=$box($sifatChecked['Pribadi'])?>Pribadi
                    <?=$box($sifatChecked['Rahasia'])?>Rahasia
                </div>
            </td>
        </tr>

        <tr class="r-hal">
            <td colspan="2"><i>Hal:</i> <?=e($sk['perihal'])?></td>
        </tr>

        <tr class="r-mid">
            <td class="l">
                Diteruskan kepada :
                <div style="height:8px"></div>
                <?php foreach ($teruskan as $label): ?>
                    <div class="item"><?=$box(false)?><span><?=e($label)?></span></div>
                <?php endforeach; ?>
                <div class="item"><?=$box(false)?><span>KASUBBAG ........................</span></div>
                <div class="item"><?=$box(false)?><span>ADC ....................................</span></div>
            </td>
            <td>
                Arahan :
                <div style="height:8px"></div>
                <?php foreach ($arahan as $a): ?>
                    <div class="item"><?=$box(false)?><span><?=e($a)?></span></div>
                <?php endforeach; ?>
            </td>
        </tr>

        <tr>
            <td colspan="2" class="catatan">
                <i>Catatan:</i>
                <div class="nama">Drs. Maddaremmeng, M.Si</div>
            </td>
        </tr>
    </table>
</div>
</body>
</html>
