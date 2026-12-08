<?php
require __DIR__ . '/includes/bootstrap.php';
$count = (int)$pdo->query('SELECT COUNT(*) FROM users WHERE deleted_at IS NULL')->fetchColumn();
$message = '';
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    if ($count > 0) {
        $error = 'Pengguna sudah tersedia. Demi keamanan, halaman setup awal tidak dapat digunakan lagi.';
    } else {
        $name = trim($_POST['name'] ?? '');
        $username = trim($_POST['username'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $password = $_POST['password'] ?? '';
        if ($name === '' || $username === '' || strlen($password) < 12) {
            $error = 'Nama dan username wajib diisi. Password minimal 12 karakter.';
        } elseif ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Format email tidak valid.';
        } else {
            try {
                $pdo->beginTransaction();
                $pdo->exec("INSERT IGNORE INTO units (unit_code, unit_name, level_unit, is_active) VALUES ('DITJEN_BANGDA','Direktorat Jenderal Bina Pembangunan Daerah','ESELON_I',1)");
                $parentId = (int)$pdo->query("SELECT id FROM units WHERE unit_code='DITJEN_BANGDA'")->fetchColumn();
                $stmt = $pdo->prepare("INSERT IGNORE INTO units (parent_id, unit_code, unit_name, level_unit, is_active) VALUES (?, 'ULA_ADMIN', 'Unit Layanan Administrasi', 'INTERNAL', 1)");
                $stmt->execute([$parentId]);
                $unitId = (int)$pdo->query("SELECT id FROM units WHERE unit_code='ULA_ADMIN'")->fetchColumn();
                $roleId = $pdo->query("SELECT id FROM roles WHERE role_code='SUPER_ADMIN'")->fetchColumn();
                if (!$roleId) {
                    throw new RuntimeException('Role SUPER_ADMIN tidak ditemukan. Impor database.sql terlebih dahulu.');
                }
                $stmt = $pdo->prepare('INSERT INTO users (unit_id, name, username, email, password, is_active) VALUES (?, ?, ?, ?, ?, 1)');
                $stmt->execute([$unitId, $name, $username, $email !== '' ? $email : null, password_hash($password, PASSWORD_DEFAULT)]);
                $userId = (int)$pdo->lastInsertId();
                $stmt = $pdo->prepare('INSERT INTO user_roles (user_id, role_id) VALUES (?, ?)');
                $stmt->execute([$userId, $roleId]);
                $pdo->commit();
                $message = 'Akun Super Admin berhasil dibuat. Hapus file setup_admin.php sekarang, lalu masuk melalui halaman login.';
                $count = 1;
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $error = 'Pembuatan akun gagal. Pastikan database.sql sudah diimpor dan username/email belum digunakan.';
            }
        }
    }
}
?>
<!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Setup SIPAS-BANGDA</title><link rel="stylesheet" href="assets/app.css"></head><body class="auth-body"><main class="auth-card"><div class="brand"><div class="brand-mark">SB</div><div><b>SIPAS-BANGDA</b><small>Setup administrator awal</small></div></div><h1>Buat akun Super Admin</h1><p class="muted">Halaman ini hanya digunakan satu kali untuk membuat akun pertama.</p>
<?php if ($message): ?><div class="alert success"><?=e($message)?></div><?php endif; ?>
<?php if ($error): ?><div class="alert error"><?=e($error)?></div><?php endif; ?>
<?php if ($count === 0): ?><form method="post"><input type="hidden" name="csrf_token" value="<?=e(csrf_token())?>"><label>Nama lengkap<input name="name" required maxlength="150"></label><label>Username<input name="username" required maxlength="100" autocomplete="username"></label><label>Email (opsional)<input type="email" name="email" maxlength="190"></label><label>Password (minimal 12 karakter)<input type="password" name="password" required minlength="12" autocomplete="new-password"></label><button class="btn primary full" type="submit">Buat akun Super Admin</button></form><?php else: ?><a class="btn primary full" href="login.php">Ke halaman login</a><?php endif; ?>
<p class="security-note">Jangan gunakan password contoh. Setelah akun berhasil dibuat, hapus file <b>setup_admin.php</b>.</p></main></body></html>
