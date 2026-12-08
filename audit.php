<?php
declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';
require_super_admin();

$title = 'Audit Trail & Rekam Jejak Sistem';
$active = 'audit';

// Filter parameter
$startDate     = $_GET['start_date'] ?? date('Y-m-01');
$endDate       = $_GET['end_date'] ?? date('Y-m-d');
$filterUserId  = (int)($_GET['user_id'] ?? 0);
$filterAction  = trim($_GET['action_type'] ?? '');
$filterEntity  = trim($_GET['entity_type'] ?? '');
$searchQ       = trim($_GET['q'] ?? '');

$startDateTime = $startDate . ' 00:00:00';
$endDateTime   = $endDate . ' 23:59:59';

// Ambil seluruh pengguna untuk filter
$allUsers = $pdo->query('SELECT id, name, username FROM users ORDER BY name ASC')->fetchAll();

// =============================================================================
// LOGIKA EKSPOR CSV AUDIT TRAIL
// =============================================================================
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    $filename = sprintf('Audit_Trail_SIPAS_BANGDA_%s_sd_%s.csv', $startDate, $endDate);
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Pragma: no-cache');
    header('Expires: 0');

    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF)); // BOM UTF-8

    fputcsv($out, ['KEMENTERIAN DALAM NEGERI REPUBLIK INDONESIA'], ';');
    fputcsv($out, ['DIREKTORAT JENDERAL BINA PEMBANGUNAN DAERAH'], ';');
    fputcsv($out, ['UNIT LAYANAN ADMINISTRASI (ULA)'], ';');
    fputcsv($out, ['LOG AUDIT TRAIL & REKAM JEJAK SISTEM SIPAS-BANGDA'], ';');
    fputcsv($out, ['Periode: ' . date('d/m/Y', strtotime($startDate)) . ' s/d ' . date('d/m/Y', strtotime($endDate))], ';');
    fputcsv($out, ['Dicetak oleh: ' . ($_SESSION['user']['name'] ?? 'Petugas') . ' pada ' . date('d/m/Y H:i:s')], ';');
    fputcsv($out, [], ';');

    fputcsv($out, ['No', 'Waktu Kejadian (WIB)', 'Nama Pengguna', 'Username', 'Aksi', 'Modul / Objek', 'ID Objek', 'Nilai Sebelum (Old)', 'Nilai Sesudah (New)', 'Alamat IP', 'Perangkat / User Agent'], ';');

    $sqlExport = 'SELECT a.*, u.name, u.username FROM audit_logs a LEFT JOIN users u ON u.id = a.user_id WHERE a.created_at >= ? AND a.created_at <= ?';
    $p = [$startDateTime, $endDateTime];

    if ($filterUserId > 0) { $sqlExport .= ' AND a.user_id = ?'; $p[] = $filterUserId; }
    if ($filterAction !== '') { $sqlExport .= ' AND a.action = ?'; $p[] = $filterAction; }
    if ($filterEntity !== '') { $sqlExport .= ' AND a.entity_type LIKE ?'; $p[] = '%' . $filterEntity . '%'; }
    if ($searchQ !== '') {
        $sqlExport .= ' AND (a.ip_address LIKE ? OR a.old_values LIKE ? OR a.new_values LIKE ? OR u.name LIKE ? OR u.username LIKE ?)';
        $lk = "%$searchQ%";
        $p = array_merge($p, [$lk, $lk, $lk, $lk, $lk]);
    }
    $sqlExport .= ' ORDER BY a.created_at DESC';

    $st = $pdo->prepare($sqlExport);
    $st->execute($p);
    $no = 1;
    while ($r = $st->fetch()) {
        fputcsv($out, [
            $no++,
            date('d/m/Y H:i:s', strtotime($r['created_at'])),
            $r['name'] ?? 'Sistem / Anonim',
            $r['username'] ? '@' . $r['username'] : '-',
            $r['action'],
            $r['entity_type'],
            $r['entity_id'] ?? '-',
            $r['old_values'] ?: '-',
            $r['new_values'] ?: '-',
            $r['ip_address'] ?? '-',
            $r['user_agent'] ?? '-'
        ], ';');
    }

    fclose($out);
    exit;
}

// =============================================================================
// STATISTIK RINGKASAN AUDIT PERIODE INI
// =============================================================================
$kpiAudit = [];

$st = $pdo->prepare('SELECT COUNT(*) FROM audit_logs WHERE created_at >= ? AND created_at <= ?');
$st->execute([$startDateTime, $endDateTime]);
$kpiAudit['total'] = (int)$st->fetchColumn();

$st = $pdo->prepare("SELECT COUNT(*) FROM audit_logs WHERE created_at >= ? AND created_at <= ? AND action IN ('CREATE','UPDATE','DELETE','UPDATE_USER','CREATE_USER')");
$st->execute([$startDateTime, $endDateTime]);
$kpiAudit['data_changes'] = (int)$st->fetchColumn();

$st = $pdo->prepare("SELECT COUNT(*) FROM audit_logs WHERE created_at >= ? AND created_at <= ? AND action IN ('LOGIN_SUCCESS','LOGOUT')");
$st->execute([$startDateTime, $endDateTime]);
$kpiAudit['auth_events'] = (int)$st->fetchColumn();

$st = $pdo->prepare("SELECT COUNT(*) FROM audit_logs WHERE created_at >= ? AND created_at <= ? AND action IN ('LOGIN_FAILED','RESET_PASSWORD','TOGGLE_STATUS')");
$st->execute([$startDateTime, $endDateTime]);
$kpiAudit['security_alerts'] = (int)$st->fetchColumn();

// =============================================================================
// PENGAMBILAN LOG SESUAI FILTER
// =============================================================================
$sql = 'SELECT a.*, u.name, u.username FROM audit_logs a LEFT JOIN users u ON u.id = a.user_id WHERE a.created_at >= ? AND a.created_at <= ?';
$params = [$startDateTime, $endDateTime];

if ($filterUserId > 0) {
    $sql .= ' AND a.user_id = ?';
    $params[] = $filterUserId;
}

if ($filterAction !== '') {
    $sql .= ' AND a.action = ?';
    $params[] = $filterAction;
}

if ($filterEntity !== '') {
    $sql .= ' AND a.entity_type LIKE ?';
    $params[] = '%' . $filterEntity . '%';
}

if ($searchQ !== '') {
    $sql .= ' AND (a.ip_address LIKE ? OR a.old_values LIKE ? OR a.new_values LIKE ? OR u.name LIKE ? OR u.username LIKE ?)';
    $lk = "%$searchQ%";
    $params = array_merge($params, [$lk, $lk, $lk, $lk, $lk]);
}

$sql .= ' ORDER BY a.created_at DESC LIMIT 250';
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll();

// Helper untuk tone badge aksi
function audit_action_badge(string $action): array {
    switch (strtoupper($action)) {
        case 'CREATE':
        case 'CREATE_USER':
        case 'LOGIN_SUCCESS':
            return [$action, 'green'];
        case 'UPDATE':
        case 'UPDATE_USER':
        case 'VERIFIKASI':
        case 'SETUJUI':
        case 'PERIKSA':
            return [$action, 'blue'];
        case 'LOGIN_FAILED':
        case 'RESET_PASSWORD':
        case 'TOGGLE_STATUS':
        case 'REVISI':
        case 'TOLAK':
            return [$action, 'amber'];
        case 'DELETE':
        case 'DIBATALKAN':
            return [$action, 'red'];
        default:
            return [$action, 'blue'];
    }
}

require __DIR__ . '/includes/page_top.php';
?>

<style>
/* Cetak Laporan Audit Trail */
@media print {
    body { background: #fff !important; color: #000 !important; font-size: 10pt !important; margin: 0; padding: 0; }
    .simple-top, .toolbar, .no-print, header, nav, .foot-nav { display: none !important; }
    .simple-content { max-width: 100% !important; margin: 0 !important; padding: 0 !important; }
    .panel { border: none !important; box-shadow: none !important; margin: 0 !important; padding: 0 !important; }
    .table-wrap { overflow: visible !important; }
    table { width: 100% !important; border-collapse: collapse !important; border: 1px solid #000 !important; font-size: 8.5pt !important; }
    th, td { border: 1px solid #333 !important; padding: 5px 6px !important; color: #000 !important; }
    th { background: #f0f0f0 !important; }
    .print-header { display: block !important; }
    .print-signature { display: flex !important; justify-content: space-between; margin-top: 40px; page-break-inside: avoid; }
    .status { border: 1px solid #333 !important; background: transparent !important; color: #000 !important; }
}
.print-header { display: none; margin-bottom: 20px; text-align: center; border-bottom: 3px double #000; padding-bottom: 12px; }
.print-header h2 { margin: 0; font-size: 13pt; letter-spacing: 0.5px; }
.print-header h3 { margin: 2px 0; font-size: 11pt; }
.print-header p { margin: 4px 0 0; font-size: 8.5pt; color: #333; }
.print-signature { display: none; }
</style>

<!-- KOP RESMI CETAK AUDIT TRAIL -->
<div class="print-header">
    <h2>KEMENTERIAN DALAM NEGERI REPUBLIK INDONESIA</h2>
    <h3>DIREKTORAT JENDERAL BINA PEMBANGUNAN DAERAH</h3>
    <h4 style="margin:2px 0;font-weight:700">UNIT LAYANAN ADMINISTRASI (ULA)</h4>
    <p>Jl. TMP Kalibata No. 20, Jakarta Selatan 12750 · bangda.kemendagri.go.id</p>
    <div style="margin-top:14px;border-top:1px solid #000;padding-top:8px">
        <b style="font-size:12pt;text-transform:uppercase">BERITA ACARA & REKAM JEJAK AUDIT SISTEM (AUDIT TRAIL)</b>
        <div style="font-size:9.5pt;margin-top:3px">
            Periode Penelusuran: <?=date('d F Y', strtotime($startDate))?> s/d <?=date('d F Y', strtotime($endDate))?>
        </div>
    </div>
</div>

<!-- HEADER WEB (NO PRINT) -->
<div class="no-print" style="display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:12px;margin-bottom:14px">
    <div>
        <h1 style="margin:0 0 4px">Audit Trail & Rekam Jejak Sistem</h1>
        <p class="muted" style="margin:0">
            Log forensik aktivitas pengguna, rekam jejak integritas persuratan, dan riwayat perubahan data (Append-Only).
        </p>
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap">
        <button type="button" class="btn" onclick="window.print()" style="background:#1769aa;color:#fff;padding:8px 14px;font-size:13px">
            🖨️ Cetak Berita Acara Audit
        </button>
        <?php
        $exportQuery = $_GET;
        $exportQuery['export'] = 'csv';
        $exportUrl = 'audit.php?' . http_build_query($exportQuery);
        ?>
        <a href="<?=e($exportUrl)?>" class="btn" style="background:#16845b;color:#fff;padding:8px 14px;font-size:13px;text-decoration:none">
            📥 Ekspor Log CSV
        </a>
    </div>
</div>

<!-- JAMINAN INTEGRITAS AUDIT LOG (APPEND-ONLY) -->
<div class="no-print" style="background:#f0f7ff;border:1px solid #cce3f8;border-radius:9px;padding:12px 18px;margin-bottom:18px;display:flex;align-items:center;gap:14px">
    <div style="font-size:24px">🔒</div>
    <div style="font-size:12px;line-height:1.6;color:#1c3d5a">
        <b>Prinsip Keamanan & Integritas Data (Non-Repudiation):</b>
        Seluruh log audit direkam secara otomatis oleh sistem dan bersifat <i>append-only immutable</i> (tidak dapat diedit, direvisi, atau dihapus oleh siapapun melalui antarmuka aplikasi) demi memenuhi standar pengawasan BPK / Itjen Kemendagri.
    </div>
</div>

<!-- KPI CARDS AUDIT TRAIL -->
<section class="kpi-grid no-print" style="margin-bottom:18px">
    <article class="kpi">
        <span>Total Aktivitas Periode Ini</span>
        <strong><?=number_format($kpiAudit['total'])?></strong>
        <small>Total transaksi audit terekam</small>
    </article>
    <article class="kpi">
        <span>Perubahan Data (CRUD)</span>
        <strong><?=number_format($kpiAudit['data_changes'])?></strong>
        <small>Pencatatan & pembaruan data</small>
    </article>
    <article class="kpi">
        <span>Autentikasi Pengguna</span>
        <strong><?=number_format($kpiAudit['auth_events'])?></strong>
        <small>Sesi login & logout pegawai</small>
    </article>
    <article class="kpi" style="border-left:4px solid <?=$kpiAudit['security_alerts']>0?'#a96908':'#16845b'?>">
        <span>Aktivitas Perlu Perhatian</span>
        <strong style="color:<?=$kpiAudit['security_alerts']>0?'#a96908':'#16845b'?>"><?=number_format($kpiAudit['security_alerts'])?></strong>
        <small>Login gagal, reset password, status akun</small>
    </article>
</section>

<!-- FILTER MULTI-KRITERIA (NO PRINT) -->
<section class="panel pad no-print" style="margin-bottom:18px;background:#f9fbfd">
    <form method="get" class="toolbar" style="margin:0;align-items:flex-end">
        <label style="min-width:150px">Dari Tanggal:
            <input type="date" name="start_date" value="<?=e($startDate)?>" required>
        </label>

        <label style="min-width:150px">Sampai Tanggal:
            <input type="date" name="end_date" value="<?=e($endDate)?>" required>
        </label>

        <label style="min-width:180px">Pengguna:
            <select name="user_id">
                <option value="0">-- Seluruh Pengguna --</option>
                <?php foreach ($allUsers as $u): ?>
                    <option value="<?=$u['id']?>" <?=$filterUserId === (int)$u['id'] ? 'selected' : ''?>>
                        <?=e($u['name'])?> (<?=e($u['username'])?>)
                    </option>
                <?php endforeach; ?>
            </select>
        </label>

        <label style="min-width:160px">Aksi:
            <select name="action_type">
                <option value="">-- Semua Aksi --</option>
                <optgroup label="Autentikasi">
                    <option value="LOGIN_SUCCESS" <?=$filterAction==='LOGIN_SUCCESS'?'selected':''?>>Login Berhasil</option>
                    <option value="LOGIN_FAILED" <?=$filterAction==='LOGIN_FAILED'?'selected':''?>>Login Gagal</option>
                    <option value="LOGOUT" <?=$filterAction==='LOGOUT'?'selected':''?>>Logout</option>
                </optgroup>
                <optgroup label="Persuratan & Disposisi">
                    <option value="CREATE" <?=$filterAction==='CREATE'?'selected':''?>>Pencatatan Baru (CREATE)</option>
                    <option value="UPDATE" <?=$filterAction==='UPDATE'?'selected':''?>>Pembaruan Data (UPDATE)</option>
                    <option value="VERIFIKASI" <?=$filterAction==='VERIFIKASI'?'selected':''?>>Verifikasi Administrasi</option>
                    <option value="SETUJUI" <?=$filterAction==='SETUJUI'?'selected':''?>>Persetujuan Pejabat</option>
                </optgroup>
                <optgroup label="Keamanan & Pengguna">
                    <option value="CREATE_USER" <?=$filterAction==='CREATE_USER'?'selected':''?>>Tambah Pengguna</option>
                    <option value="UPDATE_USER" <?=$filterAction==='UPDATE_USER'?'selected':''?>>Ubah Pengguna & Hak Akses</option>
                    <option value="RESET_PASSWORD" <?=$filterAction==='RESET_PASSWORD'?'selected':''?>>Reset Password</option>
                    <option value="TOGGLE_STATUS" <?=$filterAction==='TOGGLE_STATUS'?'selected':''?>>Ubah Status Aktif/Nonaktif</option>
                </optgroup>
                <optgroup label="Arsip & Sistem">
                    <option value="DOWNLOAD_FILE" <?=$filterAction==='DOWNLOAD_FILE'?'selected':''?>>Unduh Arsip Dokumen</option>
                    <option value="EXPORT_REPORT" <?=$filterAction==='EXPORT_REPORT'?'selected':''?>>Ekspor Laporan</option>
                    <option value="SYNC_REMINDERS" <?=$filterAction==='SYNC_REMINDERS'?'selected':''?>>Sinkronisasi Pengingat</option>
                </optgroup>
            </select>
        </label>

        <label style="min-width:150px">Modul / Objek:
            <select name="entity_type">
                <option value="">-- Semua Modul --</option>
                <option value="surat_masuk" <?=$filterEntity==='surat_masuk'?'selected':''?>>Surat Eksternal</option>
                <option value="surat_keluar" <?=$filterEntity==='surat_keluar'?'selected':''?>>Surat Internal</option>
                <option value="disposisi" <?=$filterEntity==='disposisi'?'selected':''?>>Disposisi</option>
                <option value="disposisi_tujuan" <?=$filterEntity==='disposisi_tujuan'?'selected':''?>>Monitoring Unit</option>
                <option value="users" <?=$filterEntity==='users'?'selected':''?>>Pengguna</option>
                <option value="auth" <?=$filterEntity==='auth'?'selected':''?>>Autentikasi</option>
                <option value="file" <?=$filterEntity==='file'?'selected':''?>>File & Arsip</option>
            </select>
        </label>

        <label style="flex:1;min-width:180px">Kata Kunci:
            <input name="q" value="<?=e($searchQ)?>" placeholder="Cari IP, ID, keterangan...">
        </label>

        <div style="display:flex;gap:6px">
            <button type="submit" class="btn primary" style="padding:10px 16px">Saring</button>
            <a href="audit.php" class="btn" style="background:#fff;border:1px solid #d6e0ea;color:#66788a;padding:10px 14px">Reset</a>
        </div>
    </form>
</section>

<!-- TABEL REKAM JEJAK AUDIT TRAIL -->
<section class="panel pad">
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;flex-wrap:wrap;gap:8px">
        <h2 style="margin:0;font-size:16px">Daftar Rekam Jejak Sistem (Audit Logs)</h2>
        <small class="muted">Menampilkan <?=count($rows)?> rekam jejak terbaru</small>
    </div>

    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th style="width:145px">Waktu (WIB)</th>
                    <th>Pengguna</th>
                    <th>Aksi</th>
                    <th>Modul / Objek</th>
                    <th>ID Objek</th>
                    <th>Rincian Data / Perubahan</th>
                    <th>Alamat IP & Perangkat</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($rows)): ?>
                    <tr>
                        <td colspan="7" class="empty">Tidak ada aktivitas tercatat yang sesuai dengan kriteria saringan.</td>
                    </tr>
                <?php else: foreach ($rows as $r): 
                    [$badgeLabel, $badgeTone] = audit_action_badge($r['action']);
                    $hasOld = !empty($r['old_values']) && $r['old_values'] !== 'null';
                    $hasNew = !empty($r['new_values']) && $r['new_values'] !== 'null';
                    $hasPayload = $hasOld || $hasNew;
                ?>
                    <tr>
                        <td>
                            <b><?=date('d-m-Y', strtotime($r['created_at']))?></b>
                            <small style="color:#71849a"><?=date('H:i:s', strtotime($r['created_at']))?></small>
                        </td>
                        <td>
                            <b><?=e($r['name'] ?? 'Sistem / Anonim')?></b>
                            <?php if (!empty($r['username'])): ?>
                                <small style="color:#71849a">@<?=e($r['username'])?></small>
                            <?php endif; ?>
                        </td>
                        <td>
                            <span class="status <?=$badgeTone?>"><?=e($badgeLabel)?></span>
                        </td>
                        <td>
                            <code><?=e($r['entity_type'])?></code>
                        </td>
                        <td>
                            <?=e((string)($r['entity_id'] ?? '-'))?>
                        </td>
                        <td>
                            <?php if ($hasPayload): ?>
                                <button type="button" class="btn small no-print" onclick='openDiffModal(<?=json_encode([
                                    "id" => $r['id'],
                                    "waktu" => date('d-m-Y H:i:s', strtotime($r['created_at'])),
                                    "user" => ($r['name'] ?? 'Sistem') . ($r['username'] ? " (@{$r['username']})" : ""),
                                    "action" => $r['action'],
                                    "entity" => $r['entity_type'],
                                    "entity_id" => $r['entity_id'] ?? '-',
                                    "ip" => $r['ip_address'] ?? '-',
                                    "ua" => $r['user_agent'] ?? '-',
                                    "old" => $r['old_values'] ? json_decode($r['old_values'], true) : null,
                                    "new" => $r['new_values'] ? json_decode($r['new_values'], true) : null
                                ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP)?>)' style="background:#eaf3fb;color:#1768a8;border:1px solid #c7dff3;font-size:11px;padding:4px 8px">
                                    🔍 Detail Perubahan
                                </button>
                                <div class="print-only" style="display:none;font-size:8pt">
                                    <?php if ($hasOld): ?><div><b>Old:</b> <?=e($r['old_values'])?></div><?php endif; ?>
                                    <?php if ($hasNew): ?><div><b>New:</b> <?=e($r['new_values'])?></div><?php endif; ?>
                                </div>
                            <?php else: ?>
                                <span class="muted" style="font-size:11px">-</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <code style="font-size:11px;color:#173f5f"><?=e($r['ip_address'] ?? '-')?></code>
                            <?php if (!empty($r['user_agent'])): ?>
                                <small style="display:block;color:#8695a3;max-width:180px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis" title="<?=e($r['user_agent'])?>">
                                    <?=e($r['user_agent'])?>
                                </small>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</section>

<!-- MODAL DETAIL INSPEKSI PERUBAHAN (PAYLOAD / DIFF INSPECTOR) -->
<div id="diffModal" style="display:none;position:fixed;top:0;left:0;width:100%;height:100%;background:rgba(16,42,67,0.55);z-index:9999;align-items:center;justify-content:center;padding:16px">
    <div style="background:#fff;border-radius:12px;width:min(95%,800px);max-height:90vh;display:flex;flex-direction:column;box-shadow:0 15px 35px rgba(0,0,0,0.25);overflow:hidden">
        <div style="padding:16px 20px;border-bottom:1px solid #e5ebf1;display:flex;justify-content:space-between;align-items:center;background:#f9fbfd">
            <div>
                <b style="font-size:15px;color:#102a43">Inspeksi Rincian Audit Trail</b>
                <div style="font-size:12px;color:#71849a" id="modalMetaInfo">-</div>
            </div>
            <button type="button" onclick="closeDiffModal()" style="background:none;border:none;font-size:20px;cursor:pointer;color:#71849a">✕</button>
        </div>

        <div style="padding:20px;overflow-y:auto;display:flex;flex-direction:column;gap:16px">
            <!-- Info Pelaku & Lingkungan -->
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:12px;background:#f4f7fb;padding:12px 14px;border-radius:8px;font-size:12px">
                <div><span class="muted">Pengguna:</span> <b id="modalUser">-</b></div>
                <div><span class="muted">Aksi:</span> <b id="modalAction">-</b></div>
                <div><span class="muted">Objek & ID:</span> <b id="modalEntity">-</b></div>
                <div><span class="muted">Alamat IP:</span> <b id="modalIp">-</b></div>
                <div style="grid-column:1/-1"><span class="muted">User Agent:</span> <span id="modalUa" style="word-break:break-all;color:#49677f">-</span></div>
            </div>

            <!-- Perbandingan Old Values vs New Values -->
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:14px" id="modalDiffGrid">
                <div>
                    <div style="font-size:12px;font-weight:700;color:#bb3b3b;margin-bottom:6px;display:flex;align-items:center;gap:6px">
                        <span>◀ Nilai Sebelum (Old Values)</span>
                    </div>
                    <pre id="modalOldJson" style="background:#fff7f7;border:1px solid #fbd6d6;border-radius:8px;padding:12px;font-size:11px;overflow-x:auto;max-height:260px;margin:0;line-height:1.5;color:#842029"></pre>
                </div>
                <div>
                    <div style="font-size:12px;font-weight:700;color:#16845b;margin-bottom:6px;display:flex;align-items:center;gap:6px">
                        <span>▶ Nilai Sesudah (New Values)</span>
                    </div>
                    <pre id="modalNewJson" style="background:#f0faf5;border:1px solid #c3edd7;border-radius:8px;padding:12px;font-size:11px;overflow-x:auto;max-height:260px;margin:0;line-height:1.5;color:#0f5132"></pre>
                </div>
            </div>
        </div>

        <div style="padding:14px 20px;border-top:1px solid #e5ebf1;display:flex;justify-content:flex-end;background:#f9fbfd">
            <button type="button" class="btn" onclick="closeDiffModal()" style="background:#102a43;color:#fff;padding:8px 16px;font-size:13px">
                Tutup
            </button>
        </div>
    </div>
</div>

<script>
function openDiffModal(data) {
    document.getElementById('modalMetaInfo').innerText = 'ID Log #' + data.id + ' · Waktu: ' + data.waktu;
    document.getElementById('modalUser').innerText = data.user;
    document.getElementById('modalAction').innerText = data.action;
    document.getElementById('modalEntity').innerText = data.entity + ' (ID: ' + data.entity_id + ')';
    document.getElementById('modalIp').innerText = data.ip;
    document.getElementById('modalUa').innerText = data.ua;

    document.getElementById('modalOldJson').innerText = data.old ? JSON.stringify(data.old, null, 2) : '(Tidak ada data sebelumnya / Entitas Baru)';
    document.getElementById('modalNewJson').innerText = data.new ? JSON.stringify(data.new, null, 2) : '(Tidak ada data nilai baru / Entitas Dihapus)';

    document.getElementById('diffModal').style.display = 'flex';
}

function closeDiffModal() {
    document.getElementById('diffModal').style.display = 'none';
}

// Tutup modal jika klik di luar area dialog
window.addEventListener('click', function(e) {
    const modal = document.getElementById('diffModal');
    if (e.target === modal) {
        closeDiffModal();
    }
});
</script>

<!-- LEMBAR PENGESAHAN BERITA ACARA (HANYA PRINT) -->
<div class="print-signature">
    <div style="text-align:center;width:250px">
        <p style="margin:0">Petugas Pemeriksa Sistem,</p>
        <div style="height:60px"></div>
        <p style="margin:0;font-weight:700;text-decoration:underline"><?=e($_SESSION['user']['name'] ?? 'Petugas ULA')?></p>
        <p style="margin:2px 0 0;font-size:9pt;color:#555">Pengelola Sistem Informasi</p>
    </div>

    <div style="text-align:center;width:250px">
        <p style="margin:0">Jakarta, <?=date('d F Y')?></p>
        <p style="margin:2px 0 0">Mengetahui,<br><b>Koordinator Unit Layanan Administrasi</b></p>
        <div style="height:50px"></div>
        <p style="margin:0;font-weight:700;text-decoration:underline">....................................................</p>
        <p style="margin:2px 0 0;font-size:9pt;color:#555">NIP. .................................................</p>
    </div>
</div>

<?php require __DIR__ . '/includes/page_bottom.php'; ?>
