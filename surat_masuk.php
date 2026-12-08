<?php
declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';
require_login();
require_role_any(['SUPER_ADMIN', 'ADMIN_PERSURATAN']);

$title = 'Daftar Surat Eksternal';
$active = 'surat_masuk';
$active_sub = 'daftar';
$notice = flash_message('ok');
$error = '';

$canManage = has_any_role(['SUPER_ADMIN', 'ADMIN_PERSURATAN']);

// =============================================================================
// AKSI: HAPUS SURAT EKSTERNAL (untuk surat yang salah input)
// =============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_surat') {
    verify_csrf();
    if (!$canManage) {
        http_response_code(403);
        exit('Akses ditolak. Hanya Administrator dan Petugas Persuratan yang dapat menghapus surat eksternal.');
    }
    $delId = (int)($_POST['surat_id'] ?? 0);
    try {
        $pdo->beginTransaction();
        $stS = $pdo->prepare("SELECT * FROM surat_masuk WHERE id = ? FOR UPDATE");
        $stS->execute([$delId]);
        $suratDel = $stS->fetch();
        if (!$suratDel) throw new RuntimeException('Surat eksternal tidak ditemukan.');

        // Lindungi jejak monitoring tindak lanjut
        $stM = $pdo->prepare("
            SELECT COUNT(*) FROM monitoring_updates mu
            JOIN disposisi_tujuan dt ON dt.id = mu.disposisi_tujuan_id
            JOIN disposisi d ON d.id = dt.disposisi_id
            WHERE d.surat_masuk_id = ?
        ");
        $stM->execute([$delId]);
        if ((int)$stM->fetchColumn() > 0) {
            throw new RuntimeException('Surat ' . $suratDel['nomor_agenda'] . ' tidak dapat dihapus karena sudah memiliki catatan monitoring tindak lanjut. Gunakan perubahan status (Dibatalkan) pada menu Edit.');
        }

        $stDid = $pdo->prepare("SELECT id FROM disposisi WHERE surat_masuk_id = ?");
        $stDid->execute([$delId]);
        $dispIds = array_map('intval', array_column($stDid->fetchAll(), 'id'));

        $stF = $pdo->prepare("SELECT storage_path, original_name FROM surat_masuk_files WHERE surat_masuk_id = ?");
        $stF->execute([$delId]);
        $files = $stF->fetchAll();

        // Hapus data turunan
        if ($dispIds) {
            $in = implode(',', $dispIds);
            $pdo->exec("DELETE FROM notifications WHERE entity_type IN ('DISPOSISI','DISPOSISI_TUJUAN') AND entity_id IN ($in)");
            $pdo->exec("DELETE FROM disposisi_tujuan WHERE disposisi_id IN ($in)");
            $pdo->exec("UPDATE disposisi SET parent_disposisi_id = NULL WHERE surat_masuk_id = " . $delId);
            $pdo->exec("DELETE FROM disposisi WHERE id IN ($in)");
        }
        $pdo->prepare("DELETE FROM notifications WHERE entity_type = 'SURAT_MASUK' AND entity_id = ?")->execute([$delId]);
        $pdo->prepare("DELETE FROM surat_masuk_files WHERE surat_masuk_id = ?")->execute([$delId]);
        $pdo->prepare("DELETE FROM surat_masuk_status_histories WHERE surat_masuk_id = ?")->execute([$delId]);
        $pdo->prepare("UPDATE surat_masuk SET duplicate_of_id = NULL WHERE duplicate_of_id = ?")->execute([$delId]);
        $pdo->prepare("DELETE FROM surat_masuk WHERE id = ?")->execute([$delId]);

        audit_log($pdo, 'DELETE_SURAT_MASUK', 'surat_masuk', $delId, [], [
            'nomor_agenda' => $suratDel['nomor_agenda'],
            'nomor_surat'  => $suratDel['nomor_surat'],
            'asal_nama'    => $suratDel['asal_nama'],
            'perihal'      => $suratDel['perihal'],
            'tanggal_surat'=> $suratDel['tanggal_surat'],
            'status'       => $suratDel['status'],
            'jumlah_disposisi' => count($dispIds),
            'berkas'       => array_column($files, 'original_name'),
        ]);
        $pdo->commit();

        // Hapus berkas fisik setelah transaksi sukses
        $root = realpath(__DIR__ . '/storage/uploads');
        foreach ($files as $f) {
            $abs = realpath(__DIR__ . '/' . $f['storage_path']);
            if ($abs && $root && str_starts_with($abs, $root) && is_file($abs)) @unlink($abs);
        }
        redirect_with('surat_masuk.php', 'ok', 'Surat eksternal ' . $suratDel['nomor_agenda'] . ' berhasil dihapus.');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = $e->getMessage();
    }
}

// =============================================================================
// AKSI: HAPUS DISPOSISI (hanya Super Admin / Admin Persuratan)
// =============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_disposisi') {
    verify_csrf();
    if (!$canManage) {
        http_response_code(403);
        exit('Akses ditolak. Hanya Administrator dan Petugas Persuratan yang dapat menghapus disposisi.');
    }
    $dispId = (int)($_POST['disposisi_id'] ?? 0);
    try {
        $pdo->beginTransaction();
        $stD = $pdo->prepare("SELECT * FROM disposisi WHERE id = ? FOR UPDATE");
        $stD->execute([$dispId]);
        $disp = $stD->fetch();
        if (!$disp) throw new RuntimeException('Disposisi tidak ditemukan.');
        $smIdDel = (int)$disp['surat_masuk_id'];

        // Lindungi jejak monitoring: disposisi yang sudah punya perkembangan tidak boleh dihapus
        $stM = $pdo->prepare("SELECT COUNT(*) FROM monitoring_updates mu JOIN disposisi_tujuan dt ON dt.id = mu.disposisi_tujuan_id WHERE dt.disposisi_id = ?");
        $stM->execute([$dispId]);
        if ((int)$stM->fetchColumn() > 0) {
            throw new RuntimeException('Disposisi tidak dapat dihapus karena sudah memiliki catatan monitoring tindak lanjut.');
        }

        $stT = $pdo->prepare("SELECT u.unit_name FROM disposisi_tujuan dt JOIN units u ON u.id = dt.unit_id WHERE dt.disposisi_id = ?");
        $stT->execute([$dispId]);
        $unitNames = array_column($stT->fetchAll(), 'unit_name');

        // Hapus berkas lembar disposisi yang terkait (disp_<id>_*)
        $stF = $pdo->prepare("SELECT id, storage_path FROM surat_masuk_files WHERE surat_masuk_id = ? AND kategori_file LIKE 'DISPOSISI%' AND storage_path LIKE ?");
        $stF->execute([$smIdDel, '%/disp\\_' . $dispId . '\\_%']);
        $files = $stF->fetchAll();
        foreach ($files as $f) {
            $pdo->prepare("DELETE FROM surat_masuk_files WHERE id = ?")->execute([$f['id']]);
        }

        $pdo->prepare("DELETE FROM disposisi_tujuan WHERE disposisi_id = ?")->execute([$dispId]);
        $pdo->prepare("DELETE FROM disposisi WHERE id = ?")->execute([$dispId]);

        // Jika tidak ada disposisi tersisa, kembalikan status surat
        $stC = $pdo->prepare("SELECT COUNT(*) FROM disposisi WHERE surat_masuk_id = ?");
        $stC->execute([$smIdDel]);
        if ((int)$stC->fetchColumn() === 0) {
            $stS = $pdo->prepare("SELECT status FROM surat_masuk WHERE id = ? FOR UPDATE");
            $stS->execute([$smIdDel]);
            $oldStatus = (string)$stS->fetchColumn();
            if ($oldStatus === 'DIDISPOSISIKAN') {
                $pdo->prepare("UPDATE surat_masuk SET status = 'DITERIMA' WHERE id = ?")->execute([$smIdDel]);
                $pdo->prepare("INSERT INTO surat_masuk_status_histories (surat_masuk_id, status_lama, status_baru, keterangan, changed_by) VALUES (?, ?, 'DITERIMA', ?, ?)")
                    ->execute([$smIdDel, $oldStatus, 'Disposisi dihapus; status dikembalikan', $_SESSION['user']['id']]);
            }
        }

        audit_log($pdo, 'DELETE_DISPOSISI', 'disposisi', $dispId, [], [
            'surat_masuk_id' => $smIdDel,
            'pemberi_arahan' => $disp['nama_pemberi_arahan'],
            'tanggal' => $disp['tanggal_disposisi'],
            'unit_tujuan' => $unitNames,
        ]);
        $pdo->commit();

        // Hapus berkas fisik setelah transaksi sukses
        foreach ($files as $f) {
            $abs = realpath(__DIR__ . '/' . $f['storage_path']);
            $root = realpath(__DIR__ . '/storage/uploads');
            if ($abs && $root && str_starts_with($abs, $root) && is_file($abs)) @unlink($abs);
        }
        redirect_with('surat_masuk.php', 'ok', 'Disposisi berhasil dihapus.');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = $e->getMessage();
    }
}

// =============================================================================
// QUERY PENCARIAN & DAFTAR SURAT MASUK
// =============================================================================
$q = trim($_GET['q'] ?? '');
$statusFilter = trim($_GET['status'] ?? '');

$sql = "
    SELECT 
        sm.*,
        (SELECT COUNT(*) FROM disposisi d WHERE d.surat_masuk_id = sm.id) AS count_disposisi,
        (SELECT f.id FROM surat_masuk_files f WHERE f.surat_masuk_id = sm.id ORDER BY f.id DESC LIMIT 1) AS file_id,
        (SELECT f.original_name FROM surat_masuk_files f WHERE f.surat_masuk_id = sm.id ORDER BY f.id DESC LIMIT 1) AS file_name
    FROM surat_masuk sm
";
$params = [];
$conditions = [];

if ($q !== '') {
    $conditions[] = "(sm.nomor_agenda LIKE ? OR sm.nomor_surat LIKE ? OR sm.perihal LIKE ? OR sm.asal_nama LIKE ?)";
    $like = '%' . $q . '%';
    $params = array_merge($params, [$like, $like, $like, $like]);
}

if ($statusFilter !== '') {
    $conditions[] = "sm.status = ?";
    $params[] = $statusFilter;
}

if (!empty($conditions)) {
    $sql .= " WHERE " . implode(' AND ', $conditions);
}

$sql .= " ORDER BY sm.tanggal_terima DESC, sm.id DESC LIMIT 200";
$st = $pdo->prepare($sql);
$st->execute($params);
$rows = $st->fetchAll();

// Data tujuan disposisi per surat (untuk modal Review)
$dispBySurat = [];
$filesBySurat = [];
if (!empty($rows)) {
    $ids = implode(',', array_map('intval', array_column($rows, 'id')));

    // Seluruh berkas per surat (surat asli, disposisi Dirjen, disposisi Sesditjen, dst.)
    $fq = $pdo->query("
        SELECT id, surat_masuk_id, kategori_file, original_name, version_no
        FROM surat_masuk_files
        WHERE surat_masuk_id IN ($ids) AND kategori_file <> 'BUKTI_TINDAK_LANJUT'
        ORDER BY surat_masuk_id ASC, version_no DESC, id DESC
    ");
    foreach ($fq->fetchAll() as $fx) {
        $filesBySurat[(int)$fx['surat_masuk_id']][] = [
            'id' => (int)$fx['id'],
            'kategori' => (string)$fx['kategori_file'],
            'nama' => (string)$fx['original_name'],
            'versi' => (int)$fx['version_no'],
        ];
    }
    $dq = $pdo->query("
        SELECT d.id AS disp_id, d.surat_masuk_id, d.tingkat_pemberi_arahan, d.nama_pemberi_arahan,
               d.tanggal_disposisi, u.unit_name, dt.status AS tujuan_status
        FROM disposisi d
        LEFT JOIN disposisi_tujuan dt ON dt.disposisi_id = d.id
        LEFT JOIN units u ON u.id = dt.unit_id
        WHERE d.surat_masuk_id IN ($ids)
        ORDER BY d.id ASC, dt.id ASC
    ");
    foreach ($dq->fetchAll() as $x) {
        $sid = (int)$x['surat_masuk_id']; $did = (int)$x['disp_id'];
        if (!isset($dispBySurat[$sid][$did])) {
            $dispBySurat[$sid][$did] = [
                'id' => $did,
                'tanggal' => date('d M Y', strtotime((string)$x['tanggal_disposisi'])),
                'pemberi' => (string)$x['nama_pemberi_arahan'],
                'tingkat' => (string)$x['tingkat_pemberi_arahan'],
                'units' => [],
            ];
        }
        if ($x['unit_name'] !== null) {
            $dispBySurat[$sid][$did]['units'][] = [
                'nama' => (string)$x['unit_name'],
                'status' => ucfirst(strtolower(str_replace('_', ' ', (string)$x['tujuan_status']))),
            ];
        }
    }
}

require __DIR__ . '/includes/page_top.php';
?>

<div style="display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:12px;margin-bottom:14px">
    <div>
        <h1 style="margin:0 0 4px;font-size:22px">Daftar Surat Eksternal</h1>
        <p style="margin:0;color:#64748b;font-size:13px">
            Seluruh data naskah surat dinas eksternal yang telah diregistrasi di Unit Layanan Administrasi (ULA).
        </p>
    </div>
    <?php if ($canManage): ?>
        <div>
            <a href="surat_masuk_registrasi.php" class="btn primary" style="padding:10px 18px">
                ➕ Registrasi Surat Eksternal Baru
            </a>
        </div>
    <?php endif; ?>
</div>

<?php if ($notice): ?><div class="notice"><?=e($notice)?></div><?php endif; ?>
<?php if ($error): ?><div class="notice err"><?=e($error)?></div><?php endif; ?>

<section class="panel pad">
    <!-- TOOLBAR PENCARIAN & FILTER -->
    <form class="toolbar" method="get">
        <label style="min-width:320px;flex:1">Pencarian Surat
            <input name="q" value="<?=e($q)?>" placeholder="Cari nomor agenda, nomor surat, perihal, atau instansi pengirim">
        </label>

        <label style="min-width:180px">Status Surat
            <select name="status">
                <option value="">-- Seluruh Status --</option>
                <option value="DITERIMA" <?=$statusFilter==='DITERIMA'?'selected':''?>>Diterima</option>
                <option value="DIDISPOSISIKAN" <?=$statusFilter==='DIDISPOSISIKAN'?'selected':''?>>Didisposisikan</option>
                <option value="DALAM_TINDAK_LANJUT" <?=$statusFilter==='DALAM_TINDAK_LANJUT'?'selected':''?>>Dalam Tindak Lanjut</option>
                <option value="SELESAI" <?=$statusFilter==='SELESAI'?'selected':''?>>Selesai</option>
            </select>
        </label>

        <button class="btn primary" type="submit">Saring Data</button>
        <?php if ($q !== '' || $statusFilter !== ''): ?>
            <a href="surat_masuk.php" class="btn" style="background:#f1f5f9;border:1px solid #cbd5e1;color:#475569">Reset</a>
        <?php endif; ?>
    </form>

    <!-- TABEL SESUAI SPESIFIKASI RANCANGAN -->
    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th style="width:45px;text-align:center">No.</th>
                    <th style="min-width:125px">Nomor Agenda</th>
                    <th style="min-width:115px">Tanggal Diterima</th>
                    <th style="min-width:180px">Surat Dari</th>
                    <th style="min-width:160px">Nomor Surat</th>
                    <th style="min-width:240px">Perihal</th>
                    <th style="min-width:110px">Status</th>
                    <th style="text-align:center;min-width:220px">Aksi</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($rows)): ?>
                    <tr>
                        <td colspan="8" class="empty">Tidak ada data surat eksternal yang ditemukan.</td>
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
                        </td>

                        <!-- 3. TANGGAL DITERIMA -->
                        <td>
                            <?=date('d/m/Y', strtotime($r['tanggal_terima']))?>
                        </td>

                        <!-- 4. SURAT DARI -->
                        <td>
                            <b style="color:#0f172a"><?=e($r['asal_nama'])?></b>
                        </td>

                        <!-- 5. NOMOR SURAT -->
                        <td>
                            <span style="font-weight:600;color:#1e293b"><?=e($r['nomor_surat'])?></span>
                            <small style="display:block;color:#64748b"><?=date('d/m/Y', strtotime($r['tanggal_surat']))?></small>
                        </td>

                        <!-- 6. PERIHAL -->
                        <td>
                            <div style="font-size:13px;color:#1e293b;line-height:1.4">
                                <?=e($r['perihal'])?>
                            </div>
                            <?php if (!empty($r['arahan_menteri']) || !empty($r['arahan_sekjen_wamen'])): ?>
                                <div style="display:flex;gap:4px;margin-top:4px">
                                    <?php if (!empty($r['arahan_menteri'])): ?>
                                        <span style="font-size:10px;background:#fef9c3;color:#854d0e;padding:1px 5px;border-radius:3px;border:1px solid #fef08a">Menteri</span>
                                    <?php endif; ?>
                                    <?php if (!empty($r['arahan_sekjen_wamen'])): ?>
                                        <span style="font-size:10px;background:#dcfce7;color:#166534;padding:1px 5px;border-radius:3px;border:1px solid #bbf7d0">Sekjen/Wamen</span>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>
                        </td>

                        <!-- 7. STATUS -->
                        <td>
                            <span class="status <?=($r['status']==='SELESAI'?'green':($r['status']==='DIDISPOSISIKAN'?'blue':'amber'))?>">
                                <?=e(status_text($r['status']))?>
                            </span>
                        </td>

                        <!-- 8. AKSI: DETAIL, HAPUS (Edit dan Cetak ada di halaman detail) -->
                        <td style="text-align:center;white-space:nowrap">
                            <!-- DETAIL -->
                            <button type="button" class="btn small" style="background:#f1f5f9;border:1px solid #cbd5e1;color:#1e293b" onclick="openReviewModal(<?=htmlspecialchars(json_encode([
                                'agenda' => $r['nomor_agenda'],
                                'asal' => $r['asal_nama'],
                                'nomor_surat' => $r['nomor_surat'],
                                'tgl_surat' => date('d F Y', strtotime($r['tanggal_surat'])),
                                'tgl_terima' => date('d F Y, H:i', strtotime($r['tanggal_terima'])),
                                'perihal' => $r['perihal'],
                                'sifat' => $r['sifat_surat'],
                                'arahan_menteri' => $r['arahan_menteri'] ?? '',
                                'arahan_sekjen' => $r['arahan_sekjen_wamen'] ?? '',
                                'status' => status_text($r['status']),
                                'file_id' => $r['file_id'],
                                'file_name' => $r['file_name'],
                                'files' => $filesBySurat[(int)$r['id']] ?? [],
                                'id' => $r['id'],
                                'disposisi' => array_values($dispBySurat[(int)$r['id']] ?? [])
                            ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP), ENT_QUOTES, 'UTF-8')?>)" title="Lihat detail surat & berkas">
                                👁️ Detail
                            </button>

                            <!-- HAPUS (surat salah input) -->
                            <?php if ($canManage): ?>
                                <form method="post" style="display:inline;margin:0"
                                      onsubmit="return confirm(<?=htmlspecialchars(json_encode('Hapus surat eksternal ' . $r['nomor_agenda'] . '? Seluruh disposisi dan berkas terkait ikut terhapus dan tidak dapat dikembalikan.'), ENT_QUOTES, 'UTF-8')?>)">
                                    <input type="hidden" name="csrf_token" value="<?=e(csrf_token())?>">
                                    <input type="hidden" name="action" value="delete_surat">
                                    <input type="hidden" name="surat_id" value="<?=(int)$r['id']?>">
                                    <button type="submit" class="btn small" style="background:#dc2626;color:#fff" title="Hapus surat yang salah input">🗑️ Hapus</button>
                                </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</section>

<!-- MODAL REVIEW DETAIL SURAT & KELENGKAPAN BERKAS -->
<div class="modal-overlay" id="reviewModal" onclick="if(event.target===this) closeReviewModal()">
    <div class="modal-box">
        <div style="display:flex;justify-content:space-between;align-items:flex-start;margin-bottom:14px;border-bottom:1px solid #e2e8f0;padding-bottom:12px">
            <div>
                <span id="revAgenda" style="font-family:monospace;font-size:14px;font-weight:700;background:#dbeafe;color:#1e40af;padding:3px 8px;border-radius:4px"></span>
                <span id="revStatus" class="status blue" style="margin-left:8px"></span>
            </div>
            <button type="button" style="background:none;border:none;font-size:20px;cursor:pointer;color:#64748b" onclick="closeReviewModal()">✕</button>
        </div>

        <div style="display:flex;flex-direction:column;gap:12px">
            <div>
                <span class="muted" style="font-size:11px;display:block">Surat Dari (Instansi Pengirim):</span>
                <b id="revAsal" style="font-size:15px;color:#0f172a"></b>
            </div>

            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:10px;background:#f8fafc;padding:12px;overflow-wrap:anywhere;border-radius:6px;border:1px solid #e2e8f0;font-size:12px">
                <div>
                    <span class="muted" style="display:block">Nomor Surat:</span>
                    <b id="revNomorSurat"></b>
                </div>
                <div>
                    <span class="muted" style="display:block">Tanggal Surat:</span>
                    <b id="revTglSurat"></b>
                </div>
                <div>
                    <span class="muted" style="display:block">Tanggal Diterima ULA:</span>
                    <b id="revTglTerima"></b>
                </div>
                <div>
                    <span class="muted" style="display:block">Sifat Surat:</span>
                    <b id="revSifat"></b>
                </div>
            </div>

            <div>
                <span class="muted" style="font-size:11px;display:block">Perihal Surat:</span>
                <div id="revPerihal" style="font-size:13px;line-height:1.5;color:#1e293b;margin-top:2px"></div>
            </div>

            <!-- Arahan Pimpinan -->
            <div id="revArahanBox" style="display:flex;flex-direction:column;gap:8px"></div>

            <!-- Tujuan Disposisi -->
            <div style="background:#fff;border:1px solid #e2e8f0;padding:12px;border-radius:6px">
                <span class="muted" style="font-size:11px;display:block;margin-bottom:6px">Tujuan Disposisi:</span>
                <div id="revDisposisiWrap"></div>
            </div>

            <!-- Berkas: surat asli dan lembar disposisi per pemberi arahan (Dirjen / Sesditjen, dst.) -->
            <div id="revFileWrap" style="display:flex;flex-direction:column;gap:10px"></div>
        </div>

        <div style="margin-top:20px;padding-top:14px;border-top:1px solid #e2e8f0;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px">
            <div id="revActionLinks" style="display:flex;gap:8px"></div>
            <button type="button" class="btn" style="background:#f1f5f9;border:1px solid #cbd5e1;color:#475569" onclick="closeReviewModal()">Tutup</button>
        </div>
    </div>
</div>

<script>
const CSRF_TOKEN = <?=json_encode(csrf_token())?>;
const CAN_MANAGE = <?=$canManage ? 'true' : 'false'?>;

function esc(v) {
    return String(v ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
}

function renderDisposisi(list) {
    const wrap = document.getElementById('revDisposisiWrap');
    if (!list || !list.length) {
        wrap.innerHTML = '<span style="color:#94a3b8;font-size:12px;font-style:italic">Belum ada disposisi yang dicatat untuk surat ini.</span>';
        return;
    }
    wrap.innerHTML = list.map(d => {
        const units = (d.units || []).map(u =>
            `<li style="margin:2px 0">${esc(u.nama)} <span style="color:#64748b;font-size:11px">(${esc(u.status)})</span></li>`
        ).join('') || '<li style="color:#94a3b8">Tidak ada unit tujuan</li>';
        const del = CAN_MANAGE ? `
            <form method="post" style="margin:0" onsubmit="return confirm('Hapus disposisi ini beserta unit tujuannya? Tindakan ini tidak dapat dibatalkan.')">
                <input type="hidden" name="csrf_token" value="${esc(CSRF_TOKEN)}">
                <input type="hidden" name="action" value="delete_disposisi">
                <input type="hidden" name="disposisi_id" value="${esc(d.id)}">
                <button type="submit" class="btn small" style="background:#dc2626;color:#fff;font-size:11px">🗑️ Hapus</button>
            </form>` : '';
        return `
            <div style="display:flex;justify-content:space-between;gap:10px;align-items:flex-start;padding:8px 0;border-bottom:1px solid #f1f5f9">
                <div style="font-size:12px">
                    <b>${esc(d.tanggal)}</b> &middot; ${esc(d.pemberi)}
                    <ul style="margin:4px 0 0 18px;padding:0">${units}</ul>
                </div>
                ${del}
            </div>`;
    }).join('');
}

const FILE_GROUPS = [
    ['SURAT_ASLI', 'Berkas Pemindaian Surat'],
    ['DISPOSISI_DIRJEN', 'Berkas Disposisi Dirjen'],
    ['DISPOSISI_SESDITJEN', 'Berkas Disposisi Sesditjen'],
    ['DISPOSISI_TUPIM', 'Berkas Disposisi Kasubbag TU Pimpinan'],
    ['DISPOSISI_LAINNYA', 'Berkas Disposisi Pimpinan Lainnya'],
    ['DISPOSISI', 'Berkas Disposisi'],
    ['LAMPIRAN', 'Lampiran'],
    ['LAINNYA', 'Berkas Lainnya']
];

function renderFiles(files) {
    const wrap = document.getElementById('revFileWrap');
    const boxes = FILE_GROUPS.map(([kode, judul]) => {
        const items = files.filter(f => f.kategori === kode);
        if (!items.length) return '';
        const rows = items.map(f => `
            <div style="display:flex;align-items:center;gap:10px;margin-top:6px">
                <span style="font-size:20px">📄</span>
                <div>
                    <b style="font-size:13px;color:#0f172a">${esc(f.nama)}</b>
                    ${items.length > 1 ? `<span style="font-size:11px;color:#64748b"> (versi ${esc(f.versi)})</span>` : ''}
                    <div style="font-size:12px;margin-top:2px">
                        <a href="file_download.php?type=SURAT_MASUK&id=${encodeURIComponent(f.id)}" target="_blank" style="color:#2563eb;font-weight:600">Unduh / Pratinjau Dokumen PDF →</a>
                    </div>
                </div>
            </div>`).join('');
        return `
            <div style="background:#f8fafc;border:1px dashed #cbd5e1;padding:12px;border-radius:6px">
                <span class="muted" style="font-size:11px;display:block;margin-bottom:2px">${esc(judul)}:</span>
                ${rows}
            </div>`;
    }).join('');
    wrap.innerHTML = boxes || `
        <div style="background:#f8fafc;border:1px dashed #cbd5e1;padding:12px;border-radius:6px">
            <span class="muted" style="font-size:11px;display:block;margin-bottom:4px">Berkas Pemindaian Surat:</span>
            <span style="color:#94a3b8;font-size:12px;font-style:italic">Belum ada berkas scan yang diunggah untuk surat ini.</span>
        </div>`;
}

function openReviewModal(data) {
    document.getElementById('revAgenda').textContent = data.agenda;
    document.getElementById('revStatus').textContent = data.status;
    document.getElementById('revAsal').textContent = data.asal;
    document.getElementById('revNomorSurat').textContent = data.nomor_surat;
    document.getElementById('revTglSurat').textContent = data.tgl_surat;
    document.getElementById('revTglTerima').textContent = data.tgl_terima;
    document.getElementById('revSifat').textContent = data.sifat;
    document.getElementById('revPerihal').textContent = data.perihal;

    renderDisposisi(data.disposisi);

    const arahanBox = document.getElementById('revArahanBox');
    arahanBox.innerHTML = '';
    if (data.arahan_menteri) {
        arahanBox.innerHTML += `
            <div style="background:#fefce8;border:1px solid #fde047;padding:10px;border-radius:6px;font-size:12px;color:#854d0e">
                <b>🏛️ Arahan Menteri:</b><br>${esc(data.arahan_menteri)}
            </div>
        `;
    }
    if (data.arahan_sekjen) {
        arahanBox.innerHTML += `
            <div style="background:#f0fdf4;border:1px solid #bbf7d0;padding:10px;border-radius:6px;font-size:12px;color:#166534">
                <b>🏛️ Arahan Sekjen / Wamen:</b><br>${esc(data.arahan_sekjen)}
            </div>
        `;
    }

    renderFiles(data.files || []);

    const actionLinks = document.getElementById('revActionLinks');
    actionLinks.innerHTML = `
        <a href="cetak_disposisi.php?id=${data.id}" target="_blank" class="btn" style="background:#16a34a;color:#fff;font-size:12px"
           title="Format lembar mengikuti Pimpinan Pemberi Arahan pada registrasi surat">
            🖨️ Cetak Lembar Disposisi
        </a>
        <a href="lembar_disposisi.php?surat_masuk_id=${data.id}" class="btn" style="background:#2563eb;color:#fff;font-size:12px">
            📝 Isi Disposisi
        </a>
        <?php if ($canManage): ?>
        <a href="surat_masuk_edit.php?id=${encodeURIComponent(data.id)}" class="btn" style="background:#0284c7;color:#fff;font-size:12px" title="Perbaiki data registrasi">
            ✏️ Edit Surat
        </a>
        <?php endif; ?>
    `;

    document.getElementById('reviewModal').classList.add('active');
}

function closeReviewModal() {
    document.getElementById('reviewModal').classList.remove('active');
}
</script>

<?php require __DIR__ . '/includes/page_bottom.php'; ?>
