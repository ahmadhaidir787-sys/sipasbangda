<?php
declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';
require_login();

$title = 'Daftar Surat Internal';
$active = 'surat_keluar';
$active_sub = 'daftar';
$notice = flash_message('ok');
$error = '';

$canManage = has_any_role(['SUPER_ADMIN', 'ADMIN_PERSURATAN', 'OPERATOR_UNIT']);
$isOperatorUnit = is_operator_unit();

// =============================================================================
// QUERY PENCARIAN & DAFTAR SURAT KELUAR
// =============================================================================
$q = trim($_GET['q'] ?? '');
$filterDir = $isOperatorUnit ? user_unit_id() : (int)($_GET['unit_id'] ?? 0);

$sql = "
    SELECT 
        sk.*,
        up.unit_name AS nama_unit_pengolah,
        up.unit_code AS kode_unit_pengolah,
        (SELECT f.id FROM surat_keluar_files f WHERE f.surat_keluar_id = sk.id ORDER BY f.id DESC LIMIT 1) AS file_id,
        (SELECT f.original_name FROM surat_keluar_files f WHERE f.surat_keluar_id = sk.id ORDER BY f.id DESC LIMIT 1) AS file_name,
        (SELECT COUNT(*) FROM surat_keluar_keterangan_histories kh WHERE kh.surat_keluar_id = sk.id) AS count_histories
    FROM surat_keluar sk
    LEFT JOIN units up ON up.id = sk.unit_pengolah_id
";
$params = [];
$conditions = [];

if ($q !== '') {
    $conditions[] = "(sk.nomor_agenda LIKE ? OR sk.nomor_nota_dinas LIKE ? OR sk.nomor_surat LIKE ? OR sk.perihal LIKE ? OR up.unit_name LIKE ? OR sk.keterangan LIKE ?)";
    $like = '%' . $q . '%';
    $params = array_merge($params, [$like, $like, $like, $like, $like, $like]);
}

if ($filterDir > 0) {
    $conditions[] = "sk.unit_pengolah_id = ?";
    $params[] = $filterDir;
}

if (!empty($conditions)) {
    $sql .= " WHERE " . implode(' AND ', $conditions);
}

$sql .= " ORDER BY sk.created_at DESC, sk.id DESC LIMIT 200";
$st = $pdo->prepare($sql);
$st->execute($params);
$rows = $st->fetchAll();

// Master Direktorat untuk Filter
$masterDirektorat = $pdo->query("
    SELECT id, unit_code, unit_name 
    FROM units 
    WHERE level_unit IN ('ESELON_I', 'ESELON_II') AND is_active = 1 
    ORDER BY FIELD(unit_code, 'DITJEN_BANGDA', 'SETDIT', 'DIT_PEIPD', 'DIT_SUPD1', 'DIT_SUPD2', 'DIT_SUPD3', 'DIT_SUPD4', 'DIT_FKKPD'), unit_name ASC
")->fetchAll();

// Jejak alur & riwayat posisi per surat (untuk modal Rincian)
$bulanSingkat = ['', 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
$tglPendek = static function (?string $d) use ($bulanSingkat): string {
    $t = $d ? strtotime($d) : false;
    return $t ? date('j', $t) . ' ' . $bulanSingkat[(int)date('n', $t)] : '-';
};
$tglPanjang = static function (?string $d) use ($bulanSingkat): string {
    $t = $d ? strtotime($d) : false;
    return $t ? date('j', $t) . ' ' . $bulanSingkat[(int)date('n', $t)] . ' ' . date('Y, H:i', $t) : '';
};
$timelineBySk = [];
if (!empty($rows)) {
    $skIds = implode(',', array_map('intval', array_column($rows, 'id')));
    $hq = $pdo->query("
        SELECT kh.surat_keluar_id, kh.keterangan, kh.created_at, u.name AS nama_petugas
        FROM surat_keluar_keterangan_histories kh
        LEFT JOIN users u ON u.id = kh.created_by
        WHERE kh.surat_keluar_id IN ($skIds)
        ORDER BY kh.created_at ASC, kh.id ASC
    ");
    foreach ($hq->fetchAll() as $h) {
        $ket = trim((string)$h['keterangan']);
        // Hanya catatan yang ditulis petugas yang ditampilkan; teks otomatis sistem dilewati.
        if (preg_match('/Catatan Perubahan:\s*(.+)$/su', $ket, $m)) {
            $catatan = trim($m[1]);                                   // dari form Edit Surat
        } elseif (preg_match('/^Perubahan data surat keluar dilakukan oleh petugas\.?$/u', $ket)
               || str_starts_with($ket, 'Registrasi surat keluar dari')) {
            continue;                                                  // log otomatis tanpa catatan
        } elseif (preg_match('/^\[(.+?)\]\s*(.*)$/su', $ket, $m)) {
            $catatan = trim($m[2]);                                   // dari Riwayat Keterangan / Monitoring: "[Tahap] catatan"
        } else {
            $catatan = $ket;
        }
        if ($catatan === '') continue;
        $timelineBySk[(int)$h['surat_keluar_id']][] = [
            'catatan' => $catatan,
            'tgl' => $tglPendek((string)$h['created_at']),
            'waktu' => $tglPanjang((string)$h['created_at']),
            'petugas' => (string)($h['nama_petugas'] ?? ''),
        ];
    }
}

require __DIR__ . '/includes/page_top.php';
?>

<div style="display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:12px;margin-bottom:14px">
    <div>
        <h1 style="margin:0 0 4px;font-size:22px">Daftar Surat Internal</h1>
        <p style="margin:0;color:#64748b;font-size:13px">
            Seluruh data naskah dinas internal dan Nota Dinas dari Direktorat Eselon II Ditjen Bina Pembangunan Daerah.
        </p>
    </div>
    <?php if ($canManage): ?>
        <div>
            <a href="surat_keluar_registrasi.php" class="btn primary" style="padding:10px 18px">
                ➕ Registrasi Surat Internal Baru
            </a>
        </div>
    <?php endif; ?>
</div>

<?php if ($notice): ?><div class="notice"><?=e($notice)?></div><?php endif; ?>
<?php if ($error): ?><div class="notice err"><?=e($error)?></div><?php endif; ?>

<section class="panel pad">
    <!-- TOOLBAR PENCARIAN & FILTER -->
    <form class="toolbar" method="get">
        <label style="min-width:300px;flex:1">Pencarian Surat Internal
            <input name="q" value="<?=e($q)?>" placeholder="Cari nomor agenda, nomor nota dinas, perihal, atau keterangan">
        </label>

        <?php if (!$isOperatorUnit): ?>
        <label style="min-width:220px">Direktorat Pengirim
            <select name="unit_id">
                <option value="0">-- Seluruh Direktorat Eselon II --</option>
                <?php foreach ($masterDirektorat as $dir): ?>
                    <option value="<?=$dir['id']?>" <?=$filterDir===$dir['id']?'selected':''?>>
                        <?=e($dir['unit_name'])?> (<?=e($dir['unit_code'])?>)
                    </option>
                <?php endforeach; ?>
            </select>
        </label>
        <?php endif; ?>

        <button class="btn primary" type="submit">Saring Data</button>
        <?php if ($q !== '' || (!$isOperatorUnit && $filterDir > 0)): ?>
            <a href="surat_keluar.php" class="btn" style="background:#f1f5f9;border:1px solid #cbd5e1;color:#475569">Reset</a>
        <?php endif; ?>
    </form>

    <!-- TABEL SESUAI SPESIFIKASI RANCANGAN -->
    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th style="width:45px;text-align:center">No.</th>
                    <th style="min-width:130px">Nomor Agenda</th>
                    <th style="min-width:180px">Surat Dari</th>
                    <th style="min-width:160px">Nomor Nota Dinas</th>
                    <th style="min-width:115px">Tanggal ND</th>
                    <th style="min-width:240px">Keterangan</th>
                    <th style="text-align:center;min-width:220px">Aksi</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($rows)): ?>
                    <tr>
                        <td colspan="7" class="empty">Tidak ada data surat internal yang ditemukan.</td>
                    </tr>
                <?php else: foreach ($rows as $idx => $r): ?>
                    <tr>
                        <!-- 1. NO -->
                        <td style="text-align:center;color:#64748b;font-weight:600">
                            <?=$idx + 1?>
                        </td>

                        <!-- 2. NOMOR AGENDA -->
                        <td>
                            <span style="font-family:monospace;font-size:13px;font-weight:700;color:#1e3a8a;background:#e0e7ff;padding:3px 7px;border-radius:4px;display:inline-block">
                                <?=e($r['nomor_agenda'])?>
                            </span>
                            <span class="status blue" style="font-size:10px;margin-top:3px;display:block">
                                <?=e(status_text($r['status']))?>
                            </span>
                            <?php if ($r['status'] === 'DISPOSISI' && !empty($r['nomor_disposisi'])): ?>
                                <small style="display:block;margin-top:3px;font-family:monospace;font-weight:700;color:#5b21b6">Disp: <?=e($r['nomor_disposisi'])?></small>
                            <?php endif; ?>
                        </td>

                        <!-- 3. SURAT DARI (DIREKTORAT ESELON II) -->
                        <td>
                            <b style="color:#0f172a"><?=e($r['nama_unit_pengolah'] ?? 'Ditjen Bangda')?></b>
                            <small style="display:block;color:#64748b"><?=e($r['kode_unit_pengolah'] ?? '-')?></small>
                        </td>

                        <!-- 4. NOMOR NOTA DINAS -->
                        <td>
                            <span style="font-weight:600;color:#166534">📋 <?=e($r['nomor_nota_dinas'] ?: '-')?></span>
                            <?php if ($r['nomor_surat']): ?>
                                <small style="display:block;color:#64748b">No Resmi: <?=e($r['nomor_surat'])?></small>
                            <?php endif; ?>
                        </td>

                        <!-- 5. TANGGAL ND -->
                        <td>
                            <?= $r['tanggal_nota_dinas'] ? date('d/m/Y', strtotime($r['tanggal_nota_dinas'])) : '-' ?>
                        </td>

                        <!-- 6. KETERANGAN -->
                        <td>
                            <div style="font-size:13px;color:#1e293b;line-height:1.4">
                                <?= $r['keterangan'] ? e(mb_strimwidth($r['keterangan'], 0, 75, '...')) : '<span class="muted">-</span>' ?>
                            </div>
                            <small style="display:block;color:#64748b;margin-top:2px">Hal: <?=e($r['perihal'])?></small>
                        </td>

                        <!-- 7. AKSI: DETAIL, RIWAYAT (Edit ada di halaman detail) -->
                        <td style="text-align:center;white-space:nowrap">
                            <!-- DETAIL -->
                            <button type="button" class="btn small" style="background:#f1f5f9;border:1px solid #cbd5e1;color:#1e293b" onclick="openDetailModal(<?=htmlspecialchars(json_encode([
                                'agenda' => $r['nomor_agenda'],
                                'surat_dari' => $r['nama_unit_pengolah'] . ' (' . $r['kode_unit_pengolah'] . ')',
                                'nomor_nd' => $r['nomor_nota_dinas'] ?: '-',
                                'tanggal_nd' => $r['tanggal_nota_dinas'] ? date('d F Y', strtotime($r['tanggal_nota_dinas'])) : '-',
                                'perihal' => $r['perihal'],
                                'tujuan' => $r['tujuan_nama'],
                                'keterangan' => $r['keterangan'] ?: '-',
                                'status' => status_text($r['status']),
                                'nomor_resmi' => $r['nomor_surat'] ?: 'Belum terbit',
                                'file_id' => $r['file_id'],
                                'file_name' => $r['file_name'],
                                'id' => $r['id'],
                                'unit_singkat' => preg_replace('/^(BANGDA_|DIT_)/', '', (string)($r['kode_unit_pengolah'] ?? '')),
                                'nomor' => ($r['nomor_nota_dinas'] ?: ($r['nomor_surat'] ?: '-')),
                                'tanggal_surat' => ($r['tanggal_nota_dinas'] ?: $r['tanggal_surat']) ? date('d F Y', strtotime((string)($r['tanggal_nota_dinas'] ?: $r['tanggal_surat']))) : '-',
                                'status_kode' => $r['status'],
                                'nomor_disposisi' => ($r['status'] === 'DISPOSISI') ? ($r['nomor_disposisi'] ?? null) : null,
                                'timeline' => $timelineBySk[(int)$r['id']] ?? []
                            ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP), ENT_QUOTES, 'UTF-8')?>)" title="Melihat seluruh data surat">
                                👁️ Detail
                            </button>

                            <!-- RIWAYAT -->
                            <a href="surat_keluar_riwayat.php?id=<?=$r['id']?>" class="btn small" style="background:#16a34a;color:#fff" title="Melihat seluruh perubahan dan catatan perkembangan surat">
                                💬 Riwayat (<?=$r['count_histories']?>)
                            </a>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</section>

<!-- MODAL RINCIAN SURAT INTERNAL -->
<style>
    #detailSkModal .modal-box { max-width: 640px; padding: 0; background: #fff; }
    .rsk-head { display:flex; align-items:center; gap:12px; padding:16px 20px; background:#f8fafc; border-bottom:1px solid #e2e8f0; position:sticky; top:0; z-index:2; border-radius:10px 10px 0 0; }
    .rsk-icon { width:38px; height:38px; border-radius:10px; background:#2563eb; display:grid; place-items:center; flex:none; }
    .rsk-title { font-size:16px; font-weight:800; color:#0f172a; line-height:1.2; }
    .rsk-sub { font-family:monospace; font-size:12px; color:#64748b; margin-top:2px; }
    .rsk-close { margin-left:auto; background:none; border:0; font-size:20px; color:#64748b; cursor:pointer; line-height:1; }
    .rsk-body { padding:18px 20px 8px; display:flex; flex-direction:column; gap:16px; }
    .rsk-card { background:#f8fafc; border:1px solid #e2e8f0; border-radius:12px; padding:14px 16px; }
    .rsk-card.blue { background:#f4f8ff; border-color:#dbe7fb; }
    .rsk-label { font-size:12px; color:#64748b; font-weight:600; display:flex; align-items:center; gap:6px; }
    .rsk-section { font-size:12px; font-weight:800; letter-spacing:.6px; text-transform:uppercase; color:#64748b; display:flex; align-items:center; gap:8px; margin-bottom:8px; }
    .rsk-nomor { font-family:monospace; font-size:15px; font-weight:800; color:#1d4ed8; display:inline-flex; align-items:center; gap:8px; margin-top:6px; }
    .rsk-copy { background:none; border:0; cursor:pointer; color:#94a3b8; padding:2px; display:inline-flex; }
    .rsk-copy:hover { color:#2563eb; }
    .rsk-badge { display:inline-block; padding:5px 14px; border-radius:999px; font-size:12px; font-weight:700; border:1px solid; }
    .rsk-badge.green { background:#dcfce7; color:#166534; border-color:#86efac; }
    .rsk-badge.blue { background:#dbeafe; color:#1e40af; border-color:#93c5fd; }
    .rsk-badge.amber { background:#fef3c7; color:#92400e; border-color:#fcd34d; }
    .rsk-grid { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:12px; }
    .rsk-val { font-size:15px; font-weight:700; color:#0f172a; margin-top:8px; word-break:break-word; }
    .rsk-val.mono { font-family:monospace; }
    .rsk-timeline { position:relative; padding-left:26px; display:flex; flex-direction:column; gap:10px; }
    .rsk-timeline::before { content:""; position:absolute; left:6px; top:10px; bottom:10px; width:2px; background:#bfdbfe; }
    .rsk-step { position:relative; background:#f8fafc; border:1px solid #e2e8f0; border-radius:10px; padding:10px 14px; font-size:13px; color:#0f172a; line-height:1.45; }
    .rsk-step::before { content:""; position:absolute; left:-26px; top:14px; width:14px; height:14px; border-radius:50%; background:#2563eb; border:2px solid #fff; box-shadow:0 0 0 1px #bfdbfe; }
    .rsk-step b { font-weight:700; }
    .rsk-step small { display:block; color:#94a3b8; font-size:11px; margin-top:3px; }
    .rsk-foot { padding:14px 20px 18px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; border-top:1px solid #e2e8f0; margin-top:8px; }
    @media (max-width:520px) { .rsk-grid { grid-template-columns:1fr; } }
</style>

<div class="modal-overlay" id="detailSkModal" onclick="if(event.target===this) closeDetailModal()">
    <div class="modal-box">
        <div class="rsk-head">
            <div class="rsk-icon">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6"/><path d="M9 13h6M9 17h6"/></svg>
            </div>
            <div>
                <div class="rsk-title" id="dtlTitle">Rincian Surat Internal</div>
                <div class="rsk-sub" id="dtlSub"></div>
            </div>
            <button type="button" class="rsk-close" onclick="closeDetailModal()" title="Tutup">✕</button>
        </div>

        <div class="rsk-body">
            <div class="rsk-card blue" style="display:flex;justify-content:space-between;align-items:flex-start;gap:10px;flex-wrap:wrap">
                <div>
                    <div class="rsk-label">Nomor Surat</div>
                    <div class="rsk-nomor">
                        <span id="dtlNomor"></span>
                        <button type="button" class="rsk-copy" id="dtlCopy" title="Salin nomor surat">
                            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>
                        </button>
                    </div>
                </div>
                <div style="text-align:right">
                    <div class="rsk-label" style="justify-content:flex-end">Status Naskah</div>
                    <span class="rsk-badge" id="dtlStatus" style="margin-top:6px"></span>
                </div>
            </div>

            <div>
                <div class="rsk-section">Hal / Perihal Lengkap</div>
                <div class="rsk-card blue" id="dtlPerihal" style="font-size:15px;font-weight:600;color:#0f172a;line-height:1.5"></div>
            </div>

            <div class="rsk-grid">
                <div class="rsk-card">
                    <div class="rsk-label">📅 Tanggal Surat</div>
                    <div class="rsk-val" id="dtlTanggal"></div>
                </div>
                <div class="rsk-card">
                    <div class="rsk-label">🏷️ Kode Klasifikasi</div>
                    <div class="rsk-val mono" id="dtlKlasifikasi"></div>
                </div>
                <div class="rsk-card" id="dtlDispCard" style="display:none">
                    <div class="rsk-label">📝 No. Disposisi</div>
                    <div class="rsk-val mono" id="dtlNoDisposisi"></div>
                </div>
                <div class="rsk-card">
                    <div class="rsk-label">Surat Dari</div>
                    <div class="rsk-val" id="dtlSuratDari" style="font-size:13px"></div>
                </div>
                <div class="rsk-card">
                    <div class="rsk-label">Tujuan Surat</div>
                    <div class="rsk-val" id="dtlTujuan" style="font-size:13px"></div>
                </div>
            </div>

            <div>
                <div class="rsk-section">⇢ Jejak Alur &amp; Riwayat Posisi</div>
                <div class="rsk-timeline" id="dtlTimeline"></div>
            </div>

            <div class="rsk-card" style="border-style:dashed">
                <div class="rsk-label" style="margin-bottom:4px">Dokumen Nota Dinas / Naskah</div>
                <div id="dtlFileWrap"></div>
            </div>
        </div>

        <div class="rsk-foot">
            <div id="dtlActionLinks" style="display:flex;gap:8px;flex-wrap:wrap"></div>
            <button type="button" class="btn" style="background:#f1f5f9;border:1px solid #cbd5e1;color:#475569" onclick="closeDetailModal()">Tutup</button>
        </div>
    </div>
</div>

<script>
function esc(v) {
    return String(v ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
}

function statusClass(kode) {
    if (['SELESAI', 'DITANDATANGANI', 'DIKIRIM', 'DISETUJUI', 'SUDAH_DINOMORI', 'DIARSIPKAN'].includes(kode)) return 'green';
    if (['KONSEP', 'DIPERIKSA', 'MENUNGGU_PERSETUJUAN'].includes(kode)) return 'amber';
    return 'blue'; // DISPOSISI dan lainnya
}

function renderTimeline(list) {
    const wrap = document.getElementById('dtlTimeline');
    if (!list || !list.length) {
        wrap.innerHTML = '<div class="rsk-step" style="color:#94a3b8;font-style:italic">Belum ada catatan perubahan.</div>';
        return;
    }
    wrap.innerHTML = list.map(t => {
        const judul = `<b>${esc(t.catatan)}</b>`;
        const meta = [t.waktu, t.petugas].filter(Boolean).map(esc).join(' · ');
        return `<div class="rsk-step">${judul} <span style="color:#64748b">(${esc(t.tgl)})</span>${meta ? `<small>${meta}</small>` : ''}</div>`;
    }).join('');
}

function openDetailModal(data) {
    document.getElementById('dtlTitle').textContent = 'Rincian Surat Internal' + (data.unit_singkat ? ' ' + data.unit_singkat : '');
    document.getElementById('dtlSub').textContent = data.nomor && data.nomor !== '-' ? data.nomor : data.agenda;
    document.getElementById('dtlNomor').textContent = data.nomor;
    document.getElementById('dtlPerihal').textContent = data.perihal;
    document.getElementById('dtlTanggal').textContent = data.tanggal_surat;
    document.getElementById('dtlSuratDari').textContent = data.surat_dari;
    document.getElementById('dtlTujuan').textContent = data.tujuan || '-';

    // Kode klasifikasi = bagian nomor sebelum garis miring pertama (mis. 100.4.3/176/PUU -> 100.4.3)
    const m = String(data.nomor || '').match(/^([^\/\s]+)\//);
    document.getElementById('dtlKlasifikasi').textContent = m ? m[1] : '-';

    const badge = document.getElementById('dtlStatus');
    badge.textContent = data.status;
    badge.className = 'rsk-badge ' + statusClass(data.status_kode);

    const copyBtn = document.getElementById('dtlCopy');
    copyBtn.onclick = function () {
        const txt = data.nomor || '';
        const done = () => { copyBtn.title = 'Tersalin!'; setTimeout(() => copyBtn.title = 'Salin nomor surat', 1500); };
        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(txt).then(done);
        } else {
            const ta = document.createElement('textarea');
            ta.value = txt; document.body.appendChild(ta); ta.select();
            try { document.execCommand('copy'); done(); } catch (e) {}
            document.body.removeChild(ta);
        }
    };

    renderTimeline(data.timeline);

    // No. Disposisi hanya tampil saat status naskah = Disposisi
    const dispCard = document.getElementById('dtlDispCard');
    dispCard.style.display = data.nomor_disposisi ? '' : 'none';
    document.getElementById('dtlNoDisposisi').textContent = data.nomor_disposisi || '';

    const fileWrap = document.getElementById('dtlFileWrap');
    if (data.file_id) {
        fileWrap.innerHTML = `
            <div style="display:flex;align-items:center;gap:10px">
                <span style="font-size:20px">📄</span>
                <div>
                    <b style="font-size:13px;color:#0f172a">${esc(data.file_name)}</b>
                    <div style="font-size:12px;margin-top:2px">
                        <a href="file_download.php?type=SURAT_KELUAR&id=${encodeURIComponent(data.file_id)}" target="_blank" style="color:#2563eb;font-weight:600">Unduh / Pratinjau Dokumen →</a>
                    </div>
                </div>
            </div>`;
    } else {
        fileWrap.innerHTML = '<span style="color:#94a3b8;font-size:12px;font-style:italic">Tidak ada dokumen naskah terlampir.</span>';
    }

    const actionLinks = document.getElementById('dtlActionLinks');
    actionLinks.innerHTML = `
        ${data.nomor_disposisi ? `<a href="cetak_disposisi_internal.php?id=${encodeURIComponent(data.id)}" target="_blank" class="btn" style="background:#7c3aed;color:#fff;font-size:12px">🖨️ Cetak Lembar Disposisi</a>` : ''}
        <a href="surat_keluar_riwayat.php?id=${encodeURIComponent(data.id)}" class="btn" style="background:#16a34a;color:#fff;font-size:12px">💬 Buka Riwayat Keterangan</a>
        <?php if ($canManage): ?><a href="surat_keluar_edit.php?id=${encodeURIComponent(data.id)}" class="btn" style="background:#0284c7;color:#fff;font-size:12px">✏️ Edit Surat</a><?php endif; ?>
    `;

    document.getElementById('detailSkModal').classList.add('active');
}

function closeDetailModal() {
    document.getElementById('detailSkModal').classList.remove('active');
}
</script>

<?php require __DIR__ . '/includes/page_bottom.php'; ?>
