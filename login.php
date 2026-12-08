<?php
require __DIR__ . '/includes/bootstrap.php';
if (is_logged_in()) { header('Location: index.php'); exit; }
$error = '';
$notice = '';

// Pesan pengalihan keamanan
$msg = $_GET['msg'] ?? '';
if ($msg === 'timeout') {
    $error = 'Sesi Anda telah berakhir karena tidak ada aktivitas selama 30 menit. Silakan masuk kembali.';
} elseif ($msg === 'deactivated') {
    $error = 'Akun Anda telah dinonaktifkan oleh Administrator. Hubungi pengelola sistem.';
} elseif ($msg === 'invalid') {
    $error = 'Sesi tidak valid demi keamanan. Silakan masuk kembali.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $now = time();
    $clientIp = $_SERVER['REMOTE_ADDR'] ?? '';

    // Pengamanan Brute-Force: Periksa kegagalan login dalam 15 menit terakhir berbasis IP
    $failCheck = $pdo->prepare("SELECT COUNT(*) FROM audit_logs WHERE action = 'LOGIN_FAILED' AND ip_address = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)");
    $failCheck->execute([$clientIp]);
    $recentFails = (int)$failCheck->fetchColumn();

    if ($recentFails >= 5) {
        $error = 'Terlalu banyak percobaan login gagal dari perangkat Anda. Demi keamanan, silakan tunggu 15 menit sebelum mencoba kembali.';
    } else {
        $identity = trim($_POST['identity'] ?? '');
        $password = $_POST['password'] ?? '';

        $stmt = $pdo->prepare('SELECT u.id, u.unit_id, u.name, u.username, u.email, u.password, u.is_active, u.deleted_at FROM users u WHERE (u.username = ? OR u.email = ?) LIMIT 1');
        $stmt->execute([$identity, $identity]);
        $user = $stmt->fetch();

        // Pencegahan Timing Attack: lakukan verifikasi dummy jika user tidak ditemukan
        $hashToVerify = $user ? $user['password'] : '$2y$10$cf17dcb6ff3a6b8c8d2345e6f7a8b9c0d1e2f3a4b5c6d7e8f9a0b';
        $isPasswordValid = password_verify($password, $hashToVerify);

        if ($user && (int)$user['is_active'] === 1 && $user['deleted_at'] === null && $isPasswordValid) {
            session_regenerate_id(true);
            $roleStmt = $pdo->prepare('SELECT r.role_code FROM roles r INNER JOIN user_roles ur ON ur.role_id=r.id WHERE ur.user_id=? AND r.is_active=1');
            $roleStmt->execute([$user['id']]);
            $_SESSION['user'] = [
                'id' => (int)$user['id'], 'unit_id' => (int)$user['unit_id'],
                'name' => $user['name'], 'username' => $user['username'],
                'email' => $user['email'], 'roles' => $roleStmt->fetchAll(PDO::FETCH_COLUMN),
            ];
            $_SESSION['last_activity'] = time();
            $_SESSION['last_user_status_check'] = time();
            $_SESSION['auth_ua_hash'] = hash('sha256', $_SERVER['HTTP_USER_AGENT'] ?? '');
            $_SESSION['login_attempts'] = [];

            $update = $pdo->prepare('UPDATE users SET last_login_at=NOW() WHERE id=?');
            $update->execute([$user['id']]);

            audit_log($pdo, 'LOGIN_SUCCESS', 'auth', (int)$user['id'], [
                'username' => $user['username'],
                'name' => $user['name']
            ]);
            header('Location: index.php'); exit;
        }

        audit_log($pdo, 'LOGIN_FAILED', 'auth', null, [
            'attempted_identity' => $identity,
            'reason' => 'Kredensial salah atau akun tidak aktif'
        ]);
        $remaining = max(0, 5 - ($recentFails + 1));
        $error = $remaining > 0
            ? "Username/email atau password salah. Sisa percobaan: $remaining kali sebelum diblokir sementara."
            : 'Terlalu banyak percobaan login gagal. Silakan tunggu 15 menit.';
    }
}
?>
<!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Login | SIPAS-BANGDA</title><link rel="stylesheet" href="assets/app.css"></head><body class="login-page"><section class="login-art"><div class="brand light"><div class="brand-mark">SB</div><div><b>SIPAS-BANGDA</b><small>Administrasi Persuratan</small></div></div><div class="art-copy"><span class="eyebrow">SISTEM INFORMASI ADMINISTRASI</span><h1>Pengelolaan surat yang tertib, terukur, dan terdokumentasi.</h1><p>Platform administrasi terpusat Unit Layanan Administrasi Ditjen Bina Pembangunan Daerah.</p><ul><li>Registrasi surat eksternal dan internal</li><li>Disposisi dan monitoring tindak lanjut</li><li>Arsip digital dan riwayat aktivitas</li></ul></div><div class="login-foot">SIPAS-BANGDA · Lingkungan pengembangan lokal</div></section><section class="login-panel"><div class="login-box"><h2>Selamat datang</h2><p>Masuk menggunakan akun petugas Unit Layanan Administrasi.</p><?php if ($error): ?><div class="alert error"><?=e($error)?></div><?php endif; ?><form method="post" autocomplete="on"><input type="hidden" name="csrf_token" value="<?=e(csrf_token())?>"><label>Username atau email<input name="identity" required autocomplete="username" autofocus></label><label>Password<input type="password" name="password" required autocomplete="current-password"></label><button class="btn primary full" type="submit">Masuk ke aplikasi</button></form>
<div style="margin-top:18px;padding:12px 14px;background:#f0fdf4;border:1px solid #bbf7d0;border-radius:8px;text-align:center">
    <b style="color:#166534;font-size:13px;display:block;margin-bottom:2px">🔍 Pegawai Direktorat?</b>
    <span style="font-size:12px;color:#475569;display:block;margin-bottom:8px">Pantau perkembangan surat dinas tanpa perlu login.</span>
    <a href="tracking.php" style="display:inline-block;background:#16a34a;color:#fff;padding:8px 14px;border-radius:6px;font-size:12px;font-weight:700;text-decoration:none">
        Lacak Perkembangan Surat Publik →
    </a>
</div>
<div class="demo-note">Akun dibuat melalui setup_admin.php. Jika belum membuat akun pertama, buka halaman setup tersebut terlebih dahulu.</div></div></section></body></html>
