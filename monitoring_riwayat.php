<?php
declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';
require_login();
require_role_any(['SUPER_ADMIN', 'ADMIN_PERSURATAN']);

$title = 'Riwayat Perkembangan Surat';
$active = 'monitoring';
$active_sub = 'riwayat';
$notice = flash_message('ok');
$error = '';

$filterJenis = $_GET['jenis'] ?? 'all'; // all, sm, sk
$search = trim($_GET['q'] ?? '');
$canManage = has_any_role(['SUPER_ADMIN', 'ADMIN_PERSURATAN']);

$statusSmOptions = [
    'BELUM_DIDISTRIBUSIKAN',
    'DIDISTRIBUSIKAN',
    'DITERIMA',
    'DALAM_PROSES',
    'MENUNGGU_VERIFIKASI',
    'SELESAI',
    'DITUTUP',
    'DIBATALKAN',
];

// =============================================================================
// PROSES EDIT RIWAYAT PERKEMBANGAN SURAT
// =============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'edit_riwayat') {
    verify_csrf();
    if (!$canManage) {
        http_response_code(403);
        exit('Akses ditolak. Hanya Administrator dan Petugas Persuratan yang berwenang mengubah riwayat.');
    }

    $jenisKode = (string)($_POST['jenis_kode'] ?? '');
    $entryId = (int)($_POST['entry_id'] ?? 0);
    $waktuRaw = trim((string)($_POST['waktu_catat'] ?? ''));
    $isiBaru = trim((string)($_POST['isi_perkembangan'] ?? ''));
    $statusBaru = (string)($_POST['status_baru'] ?? '');

    $retJenis = (string)($_POST['filter_jenis'] ?? 'all');
    $retSearch = (string)($_POST['filter_q'] ?? '');
    $redirectUrl = 'monitoring_riwayat.php?' . http_build_query(array_filter([
        'jenis' => $retJenis !== 'all' ? $retJenis : null,
        'q' => $retSearch !== '' ? $retSearch : null,
    ]));

    $ts = strtotime($waktuRaw);
    $batasRaw = trim((string)($_POST['batas_waktu'] ?? ''));
    $batasSql = null;
    if ($batasRaw !== '') {
        $bts = strtotime($batasRaw);
        if ($bts === false) {
            $error = 'Format batas waktu tidak valid.';
        } else {
            $batasSql = date('Y-m-d', $bts);
        }
    }

    if ($error === '' && (!in_array($jenisKode, ['SURAT_MASUK', 'SURAT_KELUAR', 'DISPOSISI_TUJUAN'], true) || $entryId <= 0 || $isiBaru === '' || ($jenisKode !== 'DISPOSISI_TUJUAN' && $ts === false))) {
        $error = 'Data perubahan riwayat tidak valid. Pastikan waktu dan catatan perkembangan terisi dengan benar.';
    } elseif ($error === '' && in_array($jenisKode, ['SURAT_MASUK', 'DISPOSISI_TUJUAN'], true) && !in_array($statusBaru, $statusSmOptions, true)) {
        $error = 'Status perkembangan surat eksternal tidak valid.';
    } elseif ($error === '') {
        $waktuSql = $ts !== false ? date('Y-m-d H:i:s', $ts) : date('Y-m-d H:i:s');
        try {
            $pdo->beginTransaction();

            if ($jenisKode === 'DISPOSISI_TUJUAN') {
                $qOld = $pdo->prepare('SELECT id, status, batas_waktu, catatan FROM disposisi_tujuan WHERE id = ? FOR UPDATE');
                $qOld->execute([$entryId]);
                $old = $qOld->fetch();
                if (!$old) {
                    throw new RuntimeException('Data disposisi unit tidak ditemukan.');
                }

                $pdo->prepare('UPDATE disposisi_tujuan SET status = ?, batas_waktu = ?, catatan = ? WHERE id = ?')
                    ->execute([$statusBaru, $batasSql, $isiBaru, $entryId]);

                audit_log($pdo, 'EDIT_RIWAYAT_DT', 'disposisi_tujuan', $entryId, [
                    'status' => $statusBaru,
                    'batas_waktu' => $batasSql,
                    'catatan' => $isiBaru,
                ], [
                    'status' => $old['status'],
                    'batas_waktu' => $old['batas_waktu'],
                    'catatan' => $old['catatan'],
                ]);
            } elseif ($jenisKode === 'SURAT_MASUK') {
                $qOld = $pdo->prepare('SELECT id, disposisi_tujuan_id, tanggal_informasi, status_baru, catatan FROM monitoring_updates WHERE id = ? FOR UPDATE');
                $qOld->execute([$entryId]);
                $old = $qOld->fetch();
                if (!$old) {
                    throw new RuntimeException('Data riwayat surat eksternal tidak ditemukan.');
                }

                $pdo->prepare('UPDATE monitoring_updates SET tanggal_informasi = ?, status_baru = ?, catatan = ? WHERE id = ?')
                    ->execute([$waktuSql, $statusBaru, $isiBaru, $entryId]);

                // Sinkronkan status tujuan disposisi jika entri ini merupakan catatan terbaru untuk tujuan tersebut
                $qLatest = $pdo->prepare('SELECT id FROM monitoring_updates WHERE disposisi_tujuan_id = ? ORDER BY tanggal_informasi DESC, id DESC LIMIT 1');
                $qLatest->execute([(int)$old['disposisi_tujuan_id']]);
                if ((int)$qLatest->fetchColumn() === $entryId) {
                    $pdo->prepare('UPDATE disposisi_tujuan SET status = ? WHERE id = ?')
                        ->execute([$statusBaru, (int)$old['disposisi_tujuan_id']]);
                }

                audit_log($pdo, 'EDIT_RIWAYAT_SM', 'monitoring_updates', $entryId, [
                    'tanggal_informasi' => $waktuSql,
                    'status_baru' => $statusBaru,
                    'catatan' => $isiBaru,
                ], [
                    'tanggal_informasi' => $old['tanggal_informasi'],
                    'status_baru' => $old['status_baru'],
                    'catatan' => $old['catatan'],
                ]);
            } else {
                $qOld = $pdo->prepare('SELECT id, surat_keluar_id, keterangan, created_at FROM surat_keluar_keterangan_histories WHERE id = ? FOR UPDATE');
                $qOld->execute([$entryId]);
                $old = $qOld->fetch();
                if (!$old) {
                    throw new RuntimeException('Data riwayat surat internal tidak ditemukan.');
                }

                $pdo->prepare('UPDATE surat_keluar_keterangan_histories SET created_at = ?, keterangan = ? WHERE id = ?')
                    ->execute([$waktuSql, $isiBaru, $entryId]);

                // Sinkronkan kolom keterangan terakhir pada surat_keluar jika ini catatan terbaru
                $qLatest = $pdo->prepare('SELECT id FROM surat_keluar_keterangan_histories WHERE surat_keluar_id = ? ORDER BY created_at DESC, id DESC LIMIT 1');
                $qLatest->execute([(int)$old['surat_keluar_id']]);
                if ((int)$qLatest->fetchColumn() === $entryId) {
                    $ketRingkas = preg_replace('/^\[[^\]]+\]\s*/', '', $isiBaru);
                    $pdo->prepare('UPDATE surat_keluar SET keterangan = ? WHERE id = ?')
                        ->execute([$ketRingkas, (int)$old['surat_keluar_id']]);
                }

                audit_log($pdo, 'EDIT_RIWAYAT_SK', 'surat_keluar_keterangan_histories', $entryId, [
                    'created_at' => $waktuSql,
                    'keterangan' => $isiBaru,
                ], [
                    'created_at' => $old['created_at'],
                    'keterangan' => $old['keterangan'],
                ]);
            }

            $pdo->commit();
            redirect_with($redirectUrl, 'ok', 'Catatan riwayat perkembangan surat berhasil diperbarui.');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = 'Gagal memperbarui riwayat: ' . $e->getMessage();
        }
    }
}

// =============================================================================
// QUERY RIWAYAT DARI DUA SUMBER UTAMA (monitoring_updates & surat_keluar_keterangan_histories)
// =============================================================================

// 1. Riwayat Surat Eksternal (pembaruan monitoring_updates)
$sqlSm = "
    SELECT 
        mu.id AS entry_id,
        'SURAT_MASUK' AS jenis_kode,
        'Surat Eksternal' AS jenis_label,
        sm.id AS ref_id,
        sm.nomor_agenda,
        sm.perihal,
        u.unit_name AS unit_terkait,
        mu.tanggal_informasi AS waktu_catat,
        mu.status_baru AS status_terbaru,
        dt.batas_waktu AS batas_waktu,
        mu.catatan AS isi_perkembangan,
        usr.name AS nama_petugas
    FROM monitoring_updates mu
    JOIN disposisi_tujuan dt ON dt.id = mu.disposisi_tujuan_id
    JOIN units u ON u.id = dt.unit_id
    JOIN disposisi d ON d.id = dt.disposisi_id
    JOIN surat_masuk sm ON sm.id = d.surat_masuk_id
    LEFT JOIN users usr ON usr.id = mu.dicatat_oleh
";

// 1b. Disposisi Unit Surat Eksternal yang belum memiliki entri di monitoring_updates
$sqlDt = "
    SELECT
        dt.id AS entry_id,
        'DISPOSISI_TUJUAN' AS jenis_kode,
        'Disposisi Unit' AS jenis_label,
        sm.id AS ref_id,
        sm.nomor_agenda,
        sm.perihal,
        u.unit_name AS unit_terkait,
        COALESCE(dt.tanggal_distribusi, d.tanggal_disposisi, dt.created_at) AS waktu_catat,
        dt.status AS status_terbaru,
        dt.batas_waktu AS batas_waktu,
        COALESCE(NULLIF(dt.catatan, ''), d.instruksi, 'Disposisi didistribusikan ke unit tujuan.') AS isi_perkembangan,
        usr.name AS nama_petugas
    FROM disposisi_tujuan dt
    JOIN disposisi d ON d.id = dt.disposisi_id
    JOIN surat_masuk sm ON sm.id = d.surat_masuk_id
    JOIN units u ON u.id = dt.unit_id
    LEFT JOIN users usr ON usr.id = d.dicatat_oleh
    WHERE d.status = 'AKTIF'
      AND NOT EXISTS (SELECT 1 FROM monitoring_updates mu2 WHERE mu2.disposisi_tujuan_id = dt.id)
";

// 2. Riwayat Surat Internal
$sqlSk = "
    SELECT 
        kh.id AS entry_id,
        'SURAT_KELUAR' AS jenis_kode,
        'Surat Internal' AS jenis_label,
        sk.id AS ref_id,
        sk.nomor_agenda,
        sk.perihal,
        up.unit_name AS unit_terkait,
        kh.created_at AS waktu_catat,
        'PERKEMBANGAN' AS status_terbaru,
        NULL AS batas_waktu,
        kh.keterangan AS isi_perkembangan,
        usr.name AS nama_petugas
    FROM surat_keluar_keterangan_histories kh
    JOIN surat_keluar sk ON sk.id = kh.surat_keluar_id
    LEFT JOIN units up ON up.id = sk.unit_pengolah_id
    LEFT JOIN users usr ON usr.id = kh.created_by
";

if ($filterJenis === 'sm') {
    $unionSql = "($sqlSm) UNION ALL ($sqlDt) ORDER BY waktu_catat DESC LIMIT 250";
    $rows = $pdo->query($unionSql)->fetchAll();
} elseif ($filterJenis === 'sk') {
    $unionSql = "($sqlSk) ORDER BY waktu_catat DESC LIMIT 250";
    $rows = $pdo->query($unionSql)->fetchAll();
} else {
    $unionSql = "($sqlSm) UNION ALL ($sqlDt) UNION ALL ($sqlSk) ORDER BY waktu_catat DESC LIMIT 300";
    $rows = $pdo->query($unionSql)->fetchAll();
}

// Saring berdasarkan pencarian teks jika diisi
if ($search !== '') {
    $rows = array_filter($rows, function($r) use ($search) {
        $term = strtolower($search);
        return (
            str_contains(strtolower($r['nomor_agenda']), $term) ||
            str_contains(strtolower($r['perihal']), $term) ||
            str_contains(strtolower($r['isi_perkembangan']), $term) ||
            str_contains(strtolower($r['unit_terkait'] ?? ''), $term) ||
            str_contains(strtolower($r['nama_petugas'] ?? ''), $term)
        );
    });
}

require __DIR__ . '/includes/page_top.php';
?>

<div style="display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:12px;margin-bottom:14px">
    <div>
        <h1 style="margin:0 0 4px;font-size:22px">Riwayat Perkembangan Surat</h1>
        <p style="margin:0;color:#64748b;font-size:13px">
            Catatan log linimasa seluruh aktivitas pembaruan perkembangan surat eksternal dan surat internal yang dicatat oleh petugas ULA.
        </p>
    </div>
    <div>
        <a href="monitoring.php" class="btn" style="background:#fff;border:1px solid #cbd5e1;color:#334155;font-size:12px">
            📋 Daftar Monitoring
        </a>
        <a href="tracking.php" target="_blank" class="btn" style="background:#0284c7;color:#fff;font-size:12px;margin-left:6px">
            🔍 Halaman Publik ↗
        </a>
    </div>
</div>

<?php if ($notice): ?><div class="notice"><?=e($notice)?></div><?php endif; ?>
<?php if ($error): ?><div class="notice err"><?=e($error)?></div><?php endif; ?>

<section class="panel pad">
    <!-- TOOLBAR SARING RIWAYAT -->
    <form class="toolbar" method="get">
        <label style="min-width:300px;flex:1">Pencarian Riwayat
            <input name="q" value="<?=e($search)?>" placeholder="Cari nomor agenda, perihal, isi catatan, atau nama petugas ULA">
        </label>

        <label style="min-width:180px">Jenis Surat
            <select name="jenis">
                <option value="all" <?=$filterJenis==='all'?'selected':''?>>-- Semua Jenis Surat --</option>
                <option value="sm" <?=$filterJenis==='sm'?'selected':''?>>✉️ Surat Eksternal Saja</option>
                <option value="sk" <?=$filterJenis==='sk'?'selected':''?>>➤ Surat Internal Saja</option>
            </select>
        </label>

        <button class="btn primary" type="submit">Filter Riwayat</button>
        <?php if ($search !== '' || $filterJenis !== 'all'): ?>
            <a href="monitoring_riwayat.php" class="btn" style="background:#f1f5f9;border:1px solid #cbd5e1;color:#475569">Reset</a>
        <?php endif; ?>
    </form>

    <!-- TABEL LOG RIWAYAT KRONOLOGIS -->
    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th style="width:45px;text-align:center">No.</th>
                    <th style="min-width:135px">Waktu Pencatatan</th>
                    <th style="min-width:115px">Jenis Surat</th>
                    <th style="min-width:140px">Nomor Agenda</th>
                    <th style="min-width:160px">Unit / Direktorat</th>
                    <th style="min-width:280px">Catatan Perkembangan</th>
                    <th style="min-width:130px">Petugas ULA</th>
                    <th style="text-align:center">Aksi</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($rows)): ?>
                    <tr><td colspan="8" class="empty">Tidak ada riwayat perkembangan yang sesuai filter.</td></tr>
                <?php else: $no = 1; foreach ($rows as $r): ?>
                    <tr>
                        <td style="text-align:center;color:#64748b"><?=$no++?></td>
                        <td style="white-space:nowrap;font-size:12px">
                            <?=date('d/m/Y H:i', strtotime($r['waktu_catat']))?> WIB
                        </td>
                        <td>
                            <span style="font-size:11px;font-weight:700;padding:2px 7px;border-radius:4px;background:<?=$r['jenis_kode']==='SURAT_KELUAR'?'#dcfce7':'#dbeafe'?>;color:<?=$r['jenis_kode']==='SURAT_KELUAR'?'#166534':'#1e40af'?>">
                                <?=e($r['jenis_label'])?>
                            </span>
                        </td>
                        <td>
                            <span style="font-family:monospace;font-size:13px;font-weight:700;color:#1e3a8a">
                                <?=e($r['nomor_agenda'])?>
                            </span>
                            <small style="display:block;color:#64748b"><?=e(mb_strimwidth($r['perihal'], 0, 40, '...'))?></small>
                        </td>
                        <td>
                            <b style="color:#0f172a"><?=e($r['unit_terkait'] ?? '-')?></b>
                        </td>
                        <td>
                            <div style="font-size:13px;color:#1e293b;line-height:1.4;white-space:pre-wrap"><?=e($r['isi_perkembangan'])?></div>
                            <?php if ($r['status_terbaru'] !== 'PERKEMBANGAN'): ?>
                                <span class="status blue" style="font-size:10px;margin-top:4px">
                                    Status: <?=e(status_text($r['status_terbaru']))?>
                                </span>
                            <?php endif; ?>
                            <?php if (!empty($r['batas_waktu'])): ?>
                                <span style="font-size:11px;color:#64748b;margin-left:6px">
                                    Batas waktu: <?=date('d/m/Y', strtotime((string)$r['batas_waktu']))?>
                                </span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <span style="font-weight:600;color:#334155;font-size:12px">
                                👤 <?=e($r['nama_petugas'] ?? 'Petugas ULA')?>
                            </span>
                        </td>
                        <td style="text-align:center;white-space:nowrap">
                            <?php if ($canManage): ?>
                                <button
                                    type="button"
                                    class="btn small btn-edit-riwayat"
                                    style="background:#eff6ff;border:1px solid #bfdbfe;color:#1d4ed8;margin-right:4px"
                                    data-entry-id="<?=(int)$r['entry_id']?>"
                                    data-jenis="<?=e($r['jenis_kode'])?>"
                                    data-agenda="<?=e($r['nomor_agenda'])?>"
                                    data-waktu="<?=e(date('Y-m-d\TH:i', strtotime($r['waktu_catat'])))?>"
                                    data-batas="<?=e((string)($r['batas_waktu'] ?? ''))?>"
                                    data-status="<?=e($r['status_terbaru'])?>"
                                    data-isi="<?=e($r['isi_perkembangan'])?>"
                                    title="Edit catatan riwayat ini"
                                >
                                    ✏️ Edit
                                </button>
                            <?php endif; ?>
                            <a href="tracking.php?q=<?=urlencode($r['nomor_agenda'])?>" target="_blank" class="btn small" style="background:#f1f5f9;border:1px solid #cbd5e1;color:#1e293b" title="Buka tampilan publik surat ini">
                                🔍 Lacak
                            </a>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</section>

<?php if ($canManage): ?>
<div id="modalEditRiwayat" style="display:none;position:fixed;inset:0;background:rgba(15,23,42,.55);z-index:9999;align-items:center;justify-content:center;padding:16px">
    <div style="background:#fff;border-radius:12px;max-width:540px;width:100%;padding:20px 22px;box-shadow:0 20px 45px rgba(15,23,42,.25)">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px">
            <h2 style="margin:0;font-size:17px;color:#0f172a">Edit Catatan Riwayat Perkembangan</h2>
            <button type="button" id="btnCloseEditRiwayat" style="background:none;border:none;font-size:20px;line-height:1;cursor:pointer;color:#64748b">&times;</button>
        </div>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?=e(csrf_token())?>">
            <input type="hidden" name="action" value="edit_riwayat">
            <input type="hidden" name="entry_id" id="editEntryId">
            <input type="hidden" name="jenis_kode" id="editJenisKode">
            <input type="hidden" name="filter_jenis" value="<?=e($filterJenis)?>">
            <input type="hidden" name="filter_q" value="<?=e($search)?>">

            <div style="margin-bottom:10px;padding:8px 10px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:6px;font-size:12px;color:#334155">
                Nomor Agenda: <b id="editAgendaLabel">-</b>
            </div>

            <label id="editWaktuWrap" style="display:block;margin-bottom:10px;font-size:13px;font-weight:600;color:#334155">
                Waktu Pencatatan
                <input type="datetime-local" name="waktu_catat" id="editWaktuCatat" required style="width:100%;margin-top:4px">
            </label>

            <label id="editBatasWrap" style="display:none;margin-bottom:10px;font-size:13px;font-weight:600;color:#334155">
                Batas Waktu Tindak Lanjut
                <input type="date" name="batas_waktu" id="editBatasWaktu" style="width:100%;margin-top:4px">
            </label>

            <label id="editStatusWrap" style="display:block;margin-bottom:10px;font-size:13px;font-weight:600;color:#334155">
                Status Perkembangan
                <select name="status_baru" id="editStatusBaru" data-no-search style="width:100%;margin-top:4px">
                    <?php foreach ($statusSmOptions as $stOpt): ?>
                        <option value="<?=e($stOpt)?>"><?=e(status_text($stOpt))?></option>
                    <?php endforeach; ?>
                </select>
            </label>

            <label style="display:block;margin-bottom:14px;font-size:13px;font-weight:600;color:#334155">
                Catatan Perkembangan
                <textarea name="isi_perkembangan" id="editIsiPerkembangan" rows="4" required style="width:100%;margin-top:4px"></textarea>
            </label>

            <div style="display:flex;justify-content:flex-end;gap:8px">
                <button type="button" id="btnCancelEditRiwayat" class="btn" style="background:#f1f5f9;border:1px solid #cbd5e1;color:#334155">Batal</button>
                <button type="submit" class="btn primary">Simpan Perubahan</button>
            </div>
        </form>
    </div>
</div>
<script>
(function () {
    var modal = document.getElementById('modalEditRiwayat');
    if (!modal) return;
    var elId = document.getElementById('editEntryId');
    var elJenis = document.getElementById('editJenisKode');
    var elAgenda = document.getElementById('editAgendaLabel');
    var elWaktuWrap = document.getElementById('editWaktuWrap');
    var elWaktu = document.getElementById('editWaktuCatat');
    var elBatasWrap = document.getElementById('editBatasWrap');
    var elBatas = document.getElementById('editBatasWaktu');
    var elStatusWrap = document.getElementById('editStatusWrap');
    var elStatus = document.getElementById('editStatusBaru');
    var elIsi = document.getElementById('editIsiPerkembangan');

    function closeModal() { modal.style.display = 'none'; }

    document.querySelectorAll('.btn-edit-riwayat').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var jenis = btn.getAttribute('data-jenis') || '';
            elId.value = btn.getAttribute('data-entry-id') || '';
            elJenis.value = jenis;
            elAgenda.textContent = btn.getAttribute('data-agenda') || '-';
            elWaktu.value = btn.getAttribute('data-waktu') || '';
            elBatas.value = btn.getAttribute('data-batas') || '';
            elIsi.value = btn.getAttribute('data-isi') || '';

            if (jenis === 'DISPOSISI_TUJUAN') {
                elWaktuWrap.style.display = 'none';
                elWaktu.required = false;
                elBatasWrap.style.display = 'block';
                elStatusWrap.style.display = 'block';
                elStatus.value = btn.getAttribute('data-status') || 'DIDISTRIBUSIKAN';
            } else if (jenis === 'SURAT_MASUK') {
                elWaktuWrap.style.display = 'block';
                elWaktu.required = true;
                elBatasWrap.style.display = 'none';
                elStatusWrap.style.display = 'block';
                elStatus.value = btn.getAttribute('data-status') || 'DALAM_PROSES';
            } else {
                elWaktuWrap.style.display = 'block';
                elWaktu.required = true;
                elBatasWrap.style.display = 'none';
                elStatusWrap.style.display = 'none';
            }
            modal.style.display = 'flex';
        });
    });

    document.getElementById('btnCloseEditRiwayat').addEventListener('click', closeModal);
    document.getElementById('btnCancelEditRiwayat').addEventListener('click', closeModal);
    modal.addEventListener('click', function (e) {
        if (e.target === modal) closeModal();
    });
})();
</script>
<?php endif; ?>

<?php require __DIR__ . '/includes/page_bottom.php'; ?>

