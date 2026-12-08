<?php
declare(strict_types=1);

$title = $title ?? 'SIPAS-BANGDA';
$active = $active ?? '';
$active_sub = $active_sub ?? '';
$userName = $_SESSION['user']['name'] ?? 'Petugas ULA';
$userRoles = $_SESSION['user']['roles'] ?? [];
$roleDisplay = in_array('SUPER_ADMIN', $userRoles, true)
    ? 'Administrator'
    : (is_operator_unit() ? 'Operator Unit Eselon II' : 'Petugas Persuratan ULA');

$unreadNotif = is_logged_in() ? get_unread_notification_count($pdo, (int)$_SESSION['user']['id']) : 0;
?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?=e($title)?> | SIPAS-BANGDA</title>
    <link rel="stylesheet" href="assets/app.css">
    <style>
        /* =========================================================================
           TAMPILAN SIDEBAR TETAP (FIXED) & STRUKTUR HALAMAN GENTELELLA-STYLE
           ========================================================================= */
        :root {
            --sidebar-w: 250px;
            --navy-dark: #0e2238;
            --navy-mid: #15324e;
            --navy-light: #1e456b;
            --blue-accent: #2563eb;
            --line-border: #e2e8f0;
            --bg-canvas: #f4f7fb;
        }

        * { box-sizing: border-box; }
        body { margin: 0; font-family: Inter, Segoe UI, Roboto, sans-serif; background: var(--bg-canvas); color: #1e293b; overflow-x: hidden; }

        /* Container Layout */
        .app-shell { display: flex; min-height: 100vh; }

        /* Sidebar Fixed di Kiri */
        .sidebar-fixed {
            position: fixed;
            top: 0;
            left: 0;
            bottom: 0;
            width: var(--sidebar-w);
            height: 100vh;
            background: var(--navy-dark);
            color: #d6e2ed;
            overflow-y: auto;
            z-index: 1000;
            display: flex;
            flex-direction: column;
            box-shadow: 2px 0 10px rgba(0,0,0,0.12);
            transition: left 0.3s ease;
        }

        .sidebar-brand {
            padding: 20px 16px;
            display: flex;
            align-items: center;
            gap: 12px;
            border-bottom: 1px solid rgba(255,255,255,0.08);
            background: rgba(0,0,0,0.15);
        }
        .brand-badge {
            width: 38px;
            height: 38px;
            background: linear-gradient(135deg, #2563eb, #1d4ed8);
            color: #fff;
            border-radius: 9px;
            display: grid;
            place-items: center;
            font-weight: 800;
            font-size: 14px;
            box-shadow: 0 2px 6px rgba(37,99,235,0.4);
        }
        .brand-text b { display: block; font-size: 14px; color: #fff; letter-spacing: 0.5px; }
        .brand-text small { display: block; font-size: 10px; color: #94a3b8; text-transform: uppercase; margin-top: 2px; }

        .nav-category {
            font-size: 10px;
            text-transform: uppercase;
            letter-spacing: 1.2px;
            color: #64748b;
            font-weight: 800;
            padding: 18px 16px 8px;
        }

        .sidebar-nav {
            padding: 8px 10px;
            display: flex;
            flex-direction: column;
            gap: 3px;
        }

        .nav-item-link {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 10px 12px;
            border-radius: 7px;
            color: #cbd5e1;
            font-size: 13px;
            font-weight: 500;
            text-decoration: none;
            transition: all 0.15s ease;
        }
        .nav-item-link:hover {
            background: rgba(255,255,255,0.07);
            color: #fff;
        }
        .nav-item-link.active {
            background: var(--blue-accent);
            color: #fff;
            font-weight: 600;
            box-shadow: 0 2px 6px rgba(37,99,235,0.3);
        }

        /* Submenu Accordion Style */
        .submenu-toggle {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 10px 12px;
            border-radius: 7px;
            color: #cbd5e1;
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
            user-select: none;
            transition: all 0.15s ease;
        }
        .submenu-toggle:hover {
            background: rgba(255,255,255,0.07);
            color: #fff;
        }
        .submenu-toggle.active-parent {
            background: rgba(255,255,255,0.12);
            color: #fff;
        }
        .submenu-toggle .caret {
            font-size: 11px;
            transition: transform 0.2s ease;
        }

        .submenu-box {
            padding-left: 14px;
            margin: 3px 0 6px 14px;
            border-left: 2px solid rgba(255,255,255,0.15);
            display: flex;
            flex-direction: column;
            gap: 3px;
        }
        .submenu-link {
            display: flex;
            align-items: center;
            gap: 8px;
            padding: 8px 10px;
            border-radius: 6px;
            color: #94a3b8;
            font-size: 12px;
            font-weight: 500;
            text-decoration: none;
            transition: all 0.15s ease;
        }
        .submenu-link:hover {
            color: #fff;
            background: rgba(255,255,255,0.06);
        }
        .submenu-link.active {
            color: #fff;
            background: var(--blue-accent);
            font-weight: 600;
        }

        .sidebar-footer {
            margin-top: auto;
            padding: 16px;
            border-top: 1px solid rgba(255,255,255,0.08);
            background: rgba(0,0,0,0.15);
        }
        .user-card {
            display: flex;
            align-items: center;
            gap: 10px;
            margin-bottom: 10px;
        }
        .user-avatar {
            width: 32px;
            height: 32px;
            border-radius: 50%;
            background: #2563eb;
            color: #fff;
            display: grid;
            place-items: center;
            font-weight: 700;
            font-size: 13px;
        }
        .user-info b { display: block; font-size: 12px; color: #fff; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 160px; }
        .user-info small { display: block; font-size: 10px; color: #94a3b8; }

        /* Area Konten Utama */
        .main-shell {
            margin-left: var(--sidebar-w);
            flex: 1;
            min-width: 0;
            min-height: 100vh;
            display: flex;
            flex-direction: column;
            background: var(--bg-canvas);
        }

        .top-navbar {
            height: 64px;
            background: #fff;
            border-bottom: 1px solid var(--line-border);
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 0 28px;
            position: sticky;
            top: 0;
            z-index: 900;
            box-shadow: 0 1px 3px rgba(0,0,0,0.03);
        }

        .top-left {
            display: flex;
            align-items: center;
            gap: 14px;
        }
        .hamburger-btn {
            display: none;
            background: none;
            border: 1px solid #cbd5e1;
            padding: 6px 9px;
            border-radius: 6px;
            cursor: pointer;
            font-size: 16px;
            color: #334155;
        }

        .page-body {
            padding: 24px 28px;
            max-width: 1500px;
            width: 100%;
            margin: 0 auto;
            box-sizing: border-box;
            overflow-y: auto;
        }

        /* Komponen Form, Panel, Toolbar, dan Tabel */
        .panel { background: #fff; border: 1px solid var(--line-border); border-radius: 10px; box-shadow: 0 2px 6px rgba(0,0,0,0.03); }
        .panel.pad { padding: 22px; }
        .toolbar { display: flex; gap: 10px; flex-wrap: wrap; align-items: flex-end; margin: 16px 0; }
        .toolbar label, .form-grid label { display: block; font-size: 13px; color: #334155; font-weight: 600; }
        .toolbar label { margin: 0; }
        .toolbar input, .toolbar select, .form-grid input, .form-grid select, .form-grid textarea {
            display: block; width: 100%; padding: 9px 12px; border: 1px solid #cbd5e1; border-radius: 7px; margin-top: 5px; font-size: 13px; font-family: inherit; background: #fff;
        }
        .toolbar .ss-wrap { margin-top: 5px; }
        .toolbar .ss-wrap .ss-input { margin-top: 0; }
        .toolbar .btn { height: 45px; box-sizing: border-box; }
        .form-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 16px; }
        .form-grid .wide { grid-column: 1 / -1; }
        .field-hint { font-size: 12px; color: #64748b; margin-top: 4px; font-weight: normal; }

        .btn {
            display: inline-flex; align-items: center; justify-content: center; gap: 6px; border: 0; border-radius: 7px;
            padding: 9px 16px; font-weight: 600; font-size: 13px; cursor: pointer; text-decoration: none;
        }
        .btn.primary { background: var(--blue-accent); color: #fff; }
        .btn.primary:hover { background: #1d4ed8; }
        .btn.small { padding: 5px 10px; font-size: 11px; }

        .notice { padding: 12px 16px; border-radius: 8px; margin: 14px 0; background: #dcfce7; color: #166534; font-size: 13px; border: 1px solid #bbf7d0; }
        .notice.err { background: #fee2e2; color: #991b1b; border-color: #fecaca; }

        .table-wrap { overflow-x: auto; background: #fff; border-radius: 8px; border: 1px solid var(--line-border); }
        table { width: 100%; border-collapse: collapse; text-align: left; font-size: 13px; }
        th { background: #f8fafc; color: #475569; font-size: 11px; text-transform: uppercase; letter-spacing: 0.6px; padding: 12px 14px; border-bottom: 1px solid var(--line-border); }
        td { padding: 12px 14px; border-bottom: 1px solid #f1f5f9; color: #1e293b; }
        tr:hover td { background: #f8fafc; }
        .status { display: inline-block; padding: 3px 8px; border-radius: 12px; font-size: 11px; font-weight: 700; }
        .status.blue { background: #dbeafe; color: #1e40af; }
        .status.green { background: #dcfce7; color: #166534; }
        .status.amber { background: #fef3c7; color: #92400e; }
        .status.red { background: #fee2e2; color: #991b1b; }
        .empty { text-align: center; padding: 32px; color: #94a3b8; }

        /* Modal Dialog */
        .modal-overlay {
            position: fixed; top: 0; left: 0; right: 0; bottom: 0; background: rgba(15,23,42,0.6);
            display: none; place-items: center; z-index: 2000; padding: 20px;
        }
        .modal-overlay.active { display: grid; }
        .modal-box {
            background: #fff; border-radius: 10px; max-width: 750px; width: 100%; max-height: 90vh;
            overflow-y: auto; box-shadow: 0 10px 25px rgba(0,0,0,0.2); padding: 24px; position: relative;
        }

        /* Responsif Layar */
        @media(max-width: 900px) {
            .sidebar-fixed { left: calc(-1 * var(--sidebar-w)); }
            .sidebar-fixed.open { left: 0; }
            .main-shell { margin-left: 0; }
            .hamburger-btn { display: inline-block; }
            .form-grid { grid-template-columns: 1fr; }
            .form-grid .wide { grid-column: auto; }
            .page-body { padding: 16px; }
            .top-navbar { padding: 0 16px; }
        }
    </style>
</head>
<body>
<div class="app-shell">
    <!-- =====================================================================
         SIDEBAR TETAP (FIXED LEFT SIDEBAR)
         ===================================================================== -->
    <aside class="sidebar-fixed" id="sidebar">
        <!-- BRAND LOGO -->
        <div class="sidebar-brand">
            <div class="brand-badge">SB</div>
            <div class="brand-text">
                <b>SIPAS-BANGDA</b>
                <small>Ditjen Bina Bangda</small>
            </div>
        </div>

        <nav class="sidebar-nav">
            <div class="nav-category">Menu Utama</div>

            <!-- DASHBOARD -->
            <?php if (!is_operator_unit()): ?>
                <a href="index.php" class="nav-item-link <?= ($active === 'dashboard') ? 'active' : '' ?>">
                    <span>▦</span> &nbsp; Dashboard Eksekutif
                </a>
            <?php endif; ?>

            <!-- 1. STRUKTUR MENU SURAT EKSTERNAL (KHUSUS ULA / SUPER ADMIN) -->
            <?php if (has_any_role(['SUPER_ADMIN', 'ADMIN_PERSURATAN'])): ?>
                <div class="nav-item-wrapper">
                    <div class="submenu-toggle <?= ($active === 'surat_masuk') ? 'active-parent' : '' ?>" onclick="toggleSmSubmenu()">
                        <span>✉️ &nbsp; SURAT EKSTERNAL</span>
                        <span class="caret" id="smCaret"><?= ($active === 'surat_masuk') ? '▼' : '▶' ?></span>
                    </div>

                    <!-- SUBMENU: REGISTRASI, DAFTAR, DAN LEMBAR DISPOSISI -->
                    <div class="submenu-box" id="smSubmenu" style="display: <?= ($active === 'surat_masuk') ? 'flex' : 'none' ?>;">
                        <a href="surat_masuk_registrasi.php" class="submenu-link <?= ($active_sub === 'registrasi') ? 'active' : '' ?>">
                            <span>➕</span> Registrasi Surat Eksternal
                        </a>
                        <a href="surat_masuk.php" class="submenu-link <?= ($active_sub === 'daftar') ? 'active' : '' ?>">
                            <span>📋</span> Daftar Surat Eksternal
                        </a>
                        <a href="lembar_disposisi.php" class="submenu-link <?= ($active_sub === 'lembar_disposisi') ? 'active' : '' ?>">
                            <span>📝</span> Lembar Disposisi
                        </a>
                    </div>
                </div>
            <?php endif; ?>

            <!-- 2. STRUKTUR MENU SURAT INTERNAL (ULA + OPERATOR UNIT ESELON II) -->
            <?php if (has_any_role(['SUPER_ADMIN', 'ADMIN_PERSURATAN', 'OPERATOR_UNIT'])): ?>
                <div class="nav-item-wrapper">
                    <div class="submenu-toggle <?= ($active === 'surat_keluar') ? 'active-parent' : '' ?>" onclick="toggleSkSubmenu()">
                        <span>➤ &nbsp; SURAT INTERNAL</span>
                        <span class="caret" id="skCaret"><?= ($active === 'surat_keluar') ? '▼' : '▶' ?></span>
                    </div>

                    <!-- SUBMENU: REGISTRASI, DAFTAR, DAN RIWAYAT KETERANGAN SURAT -->
                    <div class="submenu-box" id="skSubmenu" style="display: <?= ($active === 'surat_keluar') ? 'flex' : 'none' ?>;">
                        <a href="surat_keluar_registrasi.php" class="submenu-link <?= ($active_sub === 'registrasi') ? 'active' : '' ?>">
                            <span>➕</span> Registrasi Surat Internal
                        </a>
                        <a href="surat_keluar.php" class="submenu-link <?= ($active_sub === 'daftar') ? 'active' : '' ?>">
                            <span>📋</span> Daftar Surat Internal
                        </a>
                        <a href="surat_keluar_riwayat.php" class="submenu-link <?= ($active_sub === 'riwayat') ? 'active' : '' ?>">
                            <span>💬</span> Riwayat Keterangan Surat Internal
                        </a>
                    </div>
                </div>
            <?php endif; ?>

            <!-- 3. STRUKTUR MENU MONITORING SURAT (KHUSUS ULA / SUPER ADMIN) -->
            <?php if (has_any_role(['SUPER_ADMIN', 'ADMIN_PERSURATAN'])): ?>
                <div class="nav-item-wrapper">
                    <div class="submenu-toggle <?= ($active === 'monitoring') ? 'active-parent' : '' ?>" onclick="toggleMonSubmenu()">
                        <span>◷ &nbsp; MONITORING SURAT</span>
                        <span class="caret" id="monCaret"><?= ($active === 'monitoring') ? '▼' : '▶' ?></span>
                    </div>

                    <!-- SUBMENU: DAFTAR MONITORING DAN RIWAYAT PERKEMBANGAN SURAT -->
                    <div class="submenu-box" id="monSubmenu" style="display: <?= ($active === 'monitoring') ? 'flex' : 'none' ?>;">
                        <a href="monitoring.php" class="submenu-link <?= ($active_sub === 'daftar') ? 'active' : '' ?>">
                            <span>📋</span> Daftar Monitoring Surat
                        </a>
                        <a href="monitoring_riwayat.php" class="submenu-link <?= ($active_sub === 'riwayat') ? 'active' : '' ?>">
                            <span>📈</span> Riwayat Perkembangan Surat
                        </a>
                    </div>
                </div>
            <?php endif; ?>

            <!-- TAUTAN KE HALAMAN PUBLIK MONITORING (TANPA LOGIN PEGAWAI DIREKTORAT) -->
            <a href="tracking.php" target="_blank" class="nav-item-link" style="color:#38bdf8;font-size:12px">
                <span>🔍</span> &nbsp; Halaman Publik Pelacakan ↗
            </a>

            <?php if (has_any_role(['SUPER_ADMIN', 'ADMIN_PERSURATAN'])): ?>
                <div class="nav-category">Administrasi & Laporan</div>
                <a href="arsip.php" class="nav-item-link <?= ($active === 'arsip') ? 'active' : '' ?>">
                    <span>▤</span> &nbsp; Arsip Digital
                </a>
                <a href="laporan.php" class="nav-item-link <?= ($active === 'laporan') ? 'active' : '' ?>">
                    <span>📊</span> &nbsp; Laporan & Rekap
                </a>
                <a href="notifikasi.php" class="nav-item-link <?= ($active === 'notifikasi') ? 'active' : '' ?>" style="display:flex;justify-content:space-between">
                    <span>🔔 &nbsp; Notifikasi</span>
                    <?php if ($unreadNotif > 0): ?>
                        <span style="background:#bb3b3b;color:#fff;font-size:10px;padding:2px 7px;border-radius:10px;font-weight:700"><?=$unreadNotif?></span>
                    <?php endif; ?>
                </a>
            <?php endif; ?>

            <!-- MENU SUPER ADMIN -->
            <?php if (has_role('SUPER_ADMIN')): ?>
                <div class="nav-category">Pengaturan Sistem</div>
                <a href="users.php" class="nav-item-link <?= ($active === 'users') ? 'active' : '' ?>">
                    <span>♙</span> &nbsp; Pengaturan Pengguna
                </a>
                <a href="master_units.php" class="nav-item-link <?= ($active === 'master_units') ? 'active' : '' ?>">
                    <span>⚙</span> &nbsp; Master Data Unit
                </a>
                <a href="backup.php" class="nav-item-link <?= ($active === 'backup') ? 'active' : '' ?>">
                    <span>💾</span> &nbsp; Cadangan Database
                </a>
                <a href="audit.php" class="nav-item-link <?= ($active === 'audit') ? 'active' : '' ?>">
                    <span>🛡️</span> &nbsp; Audit Trail Sistem
                </a>
            <?php endif; ?>
        </nav>

        <!-- FOOTER SIDEBAR -->
        <div class="sidebar-footer">
            <div class="user-card">
                <div class="user-avatar"><?=e(strtoupper(substr($userName, 0, 1)))?></div>
                <div class="user-info">
                    <b><?=e($userName)?></b>
                    <small><?=e($roleDisplay)?></small>
                </div>
            </div>
            <a href="logout.php" class="nav-item-link" style="color:#ef4444;padding:8px 10px">
                <span>↪</span> &nbsp; Keluar Sesi
            </a>
        </div>
    </aside>

    <!-- BACKDROP MOBILE -->
    <div id="sidebarBackdrop" onclick="toggleSidebarMenu()" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,0.5);z-index:950"></div>

    <!-- =====================================================================
         MAIN WRAPPER & SCROLLABLE CONTENT
         ===================================================================== -->
    <div class="main-shell">
        <header class="top-navbar">
            <div class="top-left">
                <button type="button" class="hamburger-btn" onclick="toggleSidebarMenu()" title="Buka Menu">☰</button>
                <div style="font-size:13px;color:#64748b">
                    <span>SIPAS-BANGDA</span> / <b style="color:#0f172a"><?=e($title)?></b>
                </div>
            </div>

            <div style="display:flex;align-items:center;gap:16px">
                <a href="notifikasi.php" style="position:relative;text-decoration:none;font-size:16px" title="Pemberitahuan">
                    🔔
                    <?php if ($unreadNotif > 0): ?>
                        <span style="position:absolute;top:-6px;right:-8px;background:#bb3b3b;color:#fff;font-size:10px;padding:1px 5px;border-radius:10px;font-weight:700">
                            <?=$unreadNotif?>
                        </span>
                    <?php endif; ?>
                </a>
                <div style="text-align:right">
                    <b style="display:block;font-size:12px;color:#0f172a"><?=e($userName)?></b>
                    <small style="color:#64748b;font-size:11px"><?=e($roleDisplay)?></small>
                </div>
            </div>
        </header>

        <main class="page-body">
