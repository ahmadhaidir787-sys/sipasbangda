<?php
declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';
require_super_admin();

$title = 'Pengaturan Pengguna';
$active = 'users';
$notice = flash_message('ok');
$error = '';

// Ambil daftar peran utama (SUPER_ADMIN, ADMIN_PERSURATAN, OPERATOR_UNIT)
$roles = $pdo->query("
    SELECT id, role_code, role_name, description 
    FROM roles 
    WHERE is_active = 1 AND role_code IN ('SUPER_ADMIN', 'ADMIN_PERSURATAN', 'OPERATOR_UNIT')
    ORDER BY FIELD(role_code, 'SUPER_ADMIN', 'ADMIN_PERSURATAN', 'OPERATOR_UNIT')
")->fetchAll();

$unitsList = $pdo->query("
    SELECT id, unit_code, unit_name, level_unit
    FROM units
    WHERE is_active = 1 AND level_unit IN ('INTERNAL', 'ESELON_I', 'ESELON_II')
    ORDER BY FIELD(level_unit, 'INTERNAL', 'ESELON_I', 'ESELON_II'), unit_name ASC
")->fetchAll();

$ulaUnitId = (int)$pdo->query("SELECT id FROM units WHERE unit_code='ULA_ADMIN' LIMIT 1")->fetchColumn();
if (!$ulaUnitId && !empty($unitsList)) {
    $ulaUnitId = (int)$unitsList[0]['id'];
}

$roleMap = [];
foreach ($roles as $r) {
    $roleMap[$r['role_code']] = $r;
}

// Handle aksi POST
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    // =========================================================================
    // 1. TAMBAH AKUN PEGAWAI BARU
    // =========================================================================
    if ($action === 'create') {
        $name     = trim($_POST['name'] ?? '');
        $username = trim($_POST['username'] ?? '');
        $email    = trim($_POST['email'] ?? '');
        $password = $_POST['password'] ?? '';
        $unitId   = (int)($_POST['unit_id'] ?? $ulaUnitId);
        $roleIds  = array_values(array_unique(array_filter(array_map('intval', $_POST['role_ids'] ?? []))));

        if ($name === '' || $username === '' || strlen($password) < 8) {
            $error = 'Nama lengkap, username wajib diisi, dan password minimal 8 karakter.';
        } elseif (empty($roleIds)) {
            $error = 'Pilih minimal satu hak akses/peran untuk pegawai ini.';
        } elseif ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Format email tidak valid.';
        } else {
            try {
                $stUnit = $pdo->prepare("SELECT id, level_unit FROM units WHERE id = ? AND is_active = 1");
                $stUnit->execute([$unitId]);
                $unitRow = $stUnit->fetch();
                if (!$unitRow) {
                    $unitId = $ulaUnitId;
                }

                $pdo->beginTransaction();
                $stmt = $pdo->prepare('INSERT INTO users (unit_id, name, username, email, password, is_active) VALUES (?, ?, ?, ?, ?, 1)');
                $stmt->execute([
                    $unitId,
                    $name,
                    $username,
                    $email !== '' ? $email : null,
                    password_hash($password, PASSWORD_DEFAULT)
                ]);
                $newUid = (int)$pdo->lastInsertId();

                $stmtRole = $pdo->prepare('INSERT INTO user_roles (user_id, role_id) VALUES (?, ?)');
                foreach ($roleIds as $rid) {
                    $stmtRole->execute([$newUid, $rid]);
                }

                audit_log($pdo, 'CREATE_USER', 'users', $newUid, [
                    'name' => $name,
                    'username' => $username,
                    'roles_count' => count($roleIds)
                ]);

                $pdo->commit();
                redirect_with('users.php', 'ok', sprintf('Akun pegawai "%s" (@%s) berhasil dibuat dengan %d hak akses.', $name, $username, count($roleIds)));
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $error = 'Gagal membuat akun pegawai. Pastikan username atau email belum pernah digunakan sebelumnya.';
            }
        }
    }

    // =========================================================================
    // 2. UBAH DATA DAN HAK AKSES PEGAWAI
    // =========================================================================
    elseif ($action === 'update') {
        $uid      = (int)($_POST['user_id'] ?? 0);
        $name     = trim($_POST['name'] ?? '');
        $username = trim($_POST['username'] ?? '');
        $email    = trim($_POST['email'] ?? '');
        $unitId   = (int)($_POST['unit_id'] ?? $ulaUnitId);
        $roleIds  = array_values(array_unique(array_filter(array_map('intval', $_POST['role_ids'] ?? []))));

        if ($uid <= 0 || $name === '' || $username === '') {
            $error = 'Data pegawai tidak valid. Nama dan username wajib diisi.';
        } elseif (empty($roleIds)) {
            $error = 'Pegawai harus memiliki minimal satu hak akses/peran aktif.';
        } elseif ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Format email tidak valid.';
        } else {
            try {
                $stUnit = $pdo->prepare("SELECT id FROM units WHERE id = ? AND is_active = 1");
                $stUnit->execute([$unitId]);
                if (!$stUnit->fetch()) {
                    $unitId = $ulaUnitId;
                }

                // Jangan biarkan Super Admin yang sedang login menghapus role SUPER_ADMIN dari dirinya sendiri
                $currentLoggedId = (int)$_SESSION['user']['id'];
                if ($uid === $currentLoggedId) {
                    $superAdminRoleId = (int)$pdo->query("SELECT id FROM roles WHERE role_code='SUPER_ADMIN'")->fetchColumn();
                    if (!in_array($superAdminRoleId, $roleIds, true)) {
                        throw new RuntimeException('Anda tidak dapat menghapus peran Administrator dari akun Anda sendiri.');
                    }
                }

                $pdo->beginTransaction();
                $stmt = $pdo->prepare('UPDATE users SET unit_id = ?, name = ?, username = ?, email = ? WHERE id = ? AND deleted_at IS NULL');
                $stmt->execute([
                    $unitId,
                    $name,
                    $username,
                    $email !== '' ? $email : null,
                    $uid
                ]);

                // Sinkronisasi hak akses (hapus relasi lama, buat relasi baru)
                $pdo->prepare('DELETE FROM user_roles WHERE user_id = ?')->execute([$uid]);
                $stmtRole = $pdo->prepare('INSERT INTO user_roles (user_id, role_id) VALUES (?, ?)');
                foreach ($roleIds as $rid) {
                    $stmtRole->execute([$uid, $rid]);
                }

                // Jika akun yang diubah adalah akun session saat ini, sinkronkan session roles
                if ($uid === $currentLoggedId) {
                    $roleStmt = $pdo->prepare('SELECT r.role_code FROM roles r INNER JOIN user_roles ur ON ur.role_id=r.id WHERE ur.user_id=? AND r.is_active=1');
                    $roleStmt->execute([$uid]);
                    $_SESSION['user']['roles'] = $roleStmt->fetchAll(PDO::FETCH_COLUMN);
                    $_SESSION['user']['name'] = $name;
                    $_SESSION['user']['unit_id'] = $unitId;
                }

                audit_log($pdo, 'UPDATE_USER', 'users', $uid, [
                    'name' => $name,
                    'username' => $username,
                    'roles_count' => count($roleIds)
                ]);

                $pdo->commit();
                redirect_with('users.php', 'ok', 'Data dan hak akses pegawai berhasil diperbarui.');
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $error = 'Gagal memperbarui akun: ' . $e->getMessage();
            }
        }
    }

    // =========================================================================
    // 3. ATUR ULANG KATA SANDI (RESET PASSWORD)
    // =========================================================================
    elseif ($action === 'reset_password') {
        $uid         = (int)($_POST['user_id'] ?? 0);
        $newPassword = $_POST['new_password'] ?? '';

        if ($uid <= 0 || strlen($newPassword) < 8) {
            $error = 'Kata sandi baru minimal 8 karakter.';
        } else {
            try {
                $hash = password_hash($newPassword, PASSWORD_DEFAULT);
                $stmt = $pdo->prepare('UPDATE users SET password = ? WHERE id = ? AND deleted_at IS NULL');
                $stmt->execute([$hash, $uid]);

                audit_log($pdo, 'RESET_PASSWORD', 'users', $uid);
                redirect_with('users.php', 'ok', 'Kata sandi pegawai berhasil diatur ulang.');
            } catch (Throwable $e) {
                $error = 'Gagal mengatur ulang kata sandi: ' . $e->getMessage();
            }
        }
    }

    // =========================================================================
    // 4. AKTIFKAN ATAU NONAKTIFKAN AKUN
    // =========================================================================
    elseif ($action === 'toggle_active') {
        $uid = (int)($_POST['user_id'] ?? 0);
        if ($uid === (int)$_SESSION['user']['id']) {
            $error = 'Akun yang sedang Anda gunakan tidak dapat dinonaktifkan.';
        } else {
            try {
                $stmt = $pdo->prepare('UPDATE users SET is_active = IF(is_active = 1, 0, 1) WHERE id = ? AND deleted_at IS NULL');
                $stmt->execute([$uid]);

                audit_log($pdo, 'TOGGLE_STATUS', 'users', $uid);
                redirect_with('users.php', 'ok', 'Status keaktifan akun berhasil diperbarui.');
            } catch (Throwable $e) {
                $error = 'Gagal mengubah status akun.';
            }
        }
    }
}

// Ambil data untuk form Edit jika ada parameter ?edit=ID
$editUser = null;
$editUserRoleIds = [];
$editId = (int)($_GET['edit'] ?? 0);
if ($editId > 0) {
    $stmtEdit = $pdo->prepare('SELECT id, unit_id, name, username, email, is_active FROM users WHERE id = ? AND deleted_at IS NULL');
    $stmtEdit->execute([$editId]);
    $editUser = $stmtEdit->fetch();

    if ($editUser) {
        $stmtRoles = $pdo->prepare('SELECT role_id FROM user_roles WHERE user_id = ?');
        $stmtRoles->execute([$editId]);
        $editUserRoleIds = array_map('intval', $stmtRoles->fetchAll(PDO::FETCH_COLUMN));
    }
}

// Ambil daftar seluruh pegawai beserta hak akses aktifnya
$users = $pdo->query("
    SELECT 
        u.id,
        u.unit_id,
        u.name,
        u.username,
        u.email,
        u.is_active,
        u.last_login_at,
        u.created_at,
        un.unit_name,
        GROUP_CONCAT(r.role_code ORDER BY r.id SEPARATOR ',') AS role_codes,
        GROUP_CONCAT(r.role_name ORDER BY r.id SEPARATOR ', ') AS role_names
    FROM users u
    LEFT JOIN units un ON un.id = u.unit_id
    LEFT JOIN user_roles ur ON ur.user_id = u.id
    LEFT JOIN roles r ON r.id = ur.role_id
    WHERE u.deleted_at IS NULL
    GROUP BY u.id
    ORDER BY u.name ASC
")->fetchAll();

require __DIR__ . '/includes/page_top.php';
?>

<div style="display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:12px;margin-bottom:12px">
    <div>
        <h1 style="margin:0 0 4px">Pengelolaan Akun Pegawai Terpusat</h1>
        <p class="muted" style="margin:0">
            Satu akun untuk setiap pegawai Unit Layanan Administrasi (ULA) dengan pengelolaan hak akses multi-peran secara terpusat.
        </p>
    </div>
    <?php if ($editUser): ?>
        <a href="users.php" class="btn small" style="background:#f4f7fb;color:#1769aa;border:1px solid #d6e0ea">
            + Tambah Pegawai Baru
        </a>
    <?php endif; ?>
</div>

<?php if ($notice): ?><div class="notice"><?=e($notice)?></div><?php endif; ?>
<?php if ($error): ?><div class="notice err"><?=e($error)?></div><?php endif; ?>

<!-- Informasi Konsep Akun Terpusat -->
<div style="background:#f0f7ff;border:1px solid #cce3f8;border-radius:9px;padding:14px 18px;margin:16px 0;font-size:13px;line-height:1.6;color:#1c3d5a">
    <b style="color:#102a43">📌 Pedoman Akun Terpusat SIPAS-BANGDA:</b>
    <ul style="margin:6px 0 0;padding-left:20px">
        <li>Setiap pegawai ULA hanya memerlukan <b>satu akun login</b>. Tidak perlu membuat akun berbeda untuk tugas yang berbeda.</li>
        <li>Satu pegawai dapat memegang <b>beberapa hak akses sekaligus</b> (misalnya Persuratan + Disposisi).</li>
        <li>Unit Eselon I dan II tidak memiliki akun aplikasi (hanya sebagai objek tujuan surat dan monitoring).</li>
    </ul>
</div>

<!-- FORM TAMBAH / UBAH PEGAWAI -->
<section class="panel pad" style="margin-top:18px">
    <h2><?= $editUser ? 'Ubah Akun & Hak Akses: ' . e($editUser['name']) : 'Tambah Akun Pegawai Baru' ?></h2>
    <p class="muted" style="font-size:13px;margin:0 0 16px">
        <?= $editUser 
            ? 'Perbarui informasi pegawai dan centang hak akses tugas yang diemban.' 
            : 'Daftarkan pegawai ULA baru dan tentukan hak akses penugasannya.' ?>
    </p>

    <form method="post" autocomplete="off">
        <input type="hidden" name="csrf_token" value="<?=e(csrf_token())?>">
        <input type="hidden" name="action" value="<?= $editUser ? 'update' : 'create' ?>">
        <?php if ($editUser): ?>
            <input type="hidden" name="user_id" value="<?=$editUser['id']?>">
        <?php endif; ?>

        <div class="form-grid">
            <label>Nama Lengkap Pegawai *
                <input name="name" required maxlength="150" value="<?=e($editUser['name'] ?? '')?>" placeholder="Contoh: Budi Santoso, S.STP">
            </label>

            <label>Username Login *
                <input name="username" required maxlength="100" value="<?=e($editUser['username'] ?? '')?>" placeholder="Contoh: budi.santoso" autocomplete="username">
            </label>

            <label>Email Dinas (Opsional)
                <input type="email" name="email" maxlength="190" value="<?=e($editUser['email'] ?? '')?>" placeholder="Contoh: budi@bangda.kemendagri.go.id">
            </label>

            <label>Unit Kerja / Direktorat *
                <select name="unit_id" required>
                    <?php
                    $selectedUnitId = $editUser ? (int)$editUser['unit_id'] : $ulaUnitId;
                    foreach ($unitsList as $un):
                    ?>
                        <option value="<?=(int)$un['id']?>" <?=$selectedUnitId === (int)$un['id'] ? 'selected' : ''?>>
                            <?=e($un['unit_name'])?> (<?=e($un['level_unit'])?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>

            <?php if (!$editUser): ?>
                <label>Kata Sandi Awal (Min. 8 karakter) *
                    <input type="password" name="password" required minlength="8" placeholder="Masukkan kata sandi awal" autocomplete="new-password">
                </label>
            <?php else: ?>
                <div style="display:flex;flex-direction:column;justify-content:center;font-size:12px;color:#71849a;padding-top:18px">
                    ℹ️ Kata sandi tidak diubah di form ini. Gunakan tombol <b>Atur Ulang Kata Sandi</b> pada tabel di bawah jika ingin mereset password.
                </div>
            <?php endif; ?>

            <div class="wide" style="margin-top:8px">
                <b style="font-size:13px;color:#102a43;display:block;margin-bottom:8px">
                    Tentukan Hak Akses / Peran Tugas Pegawai * (Dapat dicentang lebih dari satu)
                </b>

                <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:10px">
                    <?php 
                    $roleBadgeInfo = [
                        'SUPER_ADMIN'      => ['label' => 'Administrator', 'desc' => 'Mengelola konfigurasi sistem, database, dan akun pengguna', 'tone' => 'red'],
                        'ADMIN_PERSURATAN' => ['label' => 'Petugas Persuratan ULA', 'desc' => 'Input dan pengelolaan surat eksternal, surat internal, disposisi berjenjang, dan monitoring tindak lanjut', 'tone' => 'blue'],
                        'OPERATOR_UNIT'    => ['label' => 'Operator Unit Eselon II', 'desc' => 'Hanya dapat menginput dan memantau surat internal milik unit Eselon II masing-masing', 'tone' => 'green'],
                    ];

                    foreach ($roles as $r):
                        $code = $r['role_code'];
                        $info = $roleBadgeInfo[$code] ?? ['label' => $r['role_name'], 'desc' => $r['description'] ?? '', 'tone' => 'blue'];
                        $isChecked = $editUser ? in_array((int)$r['id'], $editUserRoleIds, true) : ($code === 'ADMIN_PERSURATAN');
                    ?>
                        <label style="display:flex;gap:10px;align-items:flex-start;background:#fff;border:1px solid #d6e0ea;padding:12px;border-radius:8px;cursor:pointer;margin:0">
                            <input type="checkbox" name="role_ids[]" value="<?=$r['id']?>" <?=$isChecked ? 'checked' : ''?> style="width:auto;margin-top:3px">
                            <div>
                                <b style="font-size:13px;color:#102a43"><?=e($info['label'])?></b>
                                <small style="display:block;color:#71849a;line-height:1.4;margin-top:2px"><?=e($info['desc'])?></small>
                            </div>
                        </label>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>

        <p style="margin-top:18px;display:flex;gap:10px">
            <button type="submit" class="btn primary">
                <?= $editUser ? 'Simpan Perubahan Akun' : 'Simpan Akun Pegawai' ?>
            </button>
            <?php if ($editUser): ?>
                <a href="users.php" class="btn" style="background:#f4f7fb;color:#49677f;border:1px solid #d6e0ea">
                    Batal
                </a>
            <?php endif; ?>
        </p>
    </form>
</section>

<!-- DAFTAR SELURUH PEGAWAI -->
<section class="panel pad" style="margin-top:22px">
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:14px;flex-wrap:wrap;gap:8px">
        <div>
            <h2 style="margin:0 0 2px">Daftar Akun Pegawai ULA</h2>
            <small class="muted">Total <?=count($users)?> pegawai terdaftar</small>
        </div>
    </div>

    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>Pegawai</th>
                    <th>Unit Kerja</th>
                    <th>Email Dinas</th>
                    <th>Hak Akses / Peran</th>
                    <th>Terakhir Login</th>
                    <th>Status</th>
                    <th>Aksi & Pengelolaan</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($users as $u): 
                    $uRoles = !empty($u['role_codes']) ? explode(',', $u['role_codes']) : [];
                    $isActive = ((int)$u['is_active'] === 1);
                    $isSelf = ((int)$u['id'] === (int)$_SESSION['user']['id']);
                ?>
                    <tr style="<?=$editId === (int)$u['id'] ? 'background:#f0f7ff' : ''?>">
                        <td>
                            <b><?=e($u['name'])?></b>
                            <small style="color:#71849a">@<?=e($u['username'])?><?= $isSelf ? ' <span style="color:#16845b;font-weight:700">(Anda)</span>' : '' ?></small>
                        </td>
                        <td><small style="color:#334155;font-weight:600"><?=e($u['unit_name'] ?? '-')?></small></td>
                        <td><?=e($u['email'] ?: '-')?></td>
                        <td>
                            <div style="display:flex;gap:4px;flex-wrap:wrap">
                                <?php if (empty($uRoles)): ?>
                                    <span class="status red">Belum Ada Peran</span>
                                <?php else: 
                                    foreach ($uRoles as $rc): 
                                        $info = $roleBadgeInfo[$rc] ?? ['label' => $rc, 'tone' => 'blue'];
                                    ?>
                                        <span class="status <?=e($info['tone'])?>"><?=e($info['label'])?></span>
                                    <?php endforeach; 
                                endif; ?>
                            </div>
                        </td>
                        <td>
                            <small>
                                <?= $u['last_login_at'] ? date('d-m-Y H:i', strtotime($u['last_login_at'])) : 'Belum pernah login' ?>
                            </small>
                        </td>
                        <td>
                            <span class="status <?=$isActive ? 'green' : 'red'?>">
                                <?=$isActive ? 'Aktif' : 'Nonaktif'?>
                            </span>
                        </td>
                        <td>
                            <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
                                <!-- Tombol Ubah / Edit -->
                                <a href="users.php?edit=<?=$u['id']?>" class="btn small" style="background:#eaf3fb;color:#1768a8;border:1px solid #c7dff3;font-size:12px;padding:5px 8px">
                                    ✏️ Ubah
                                </a>

                                <!-- Tombol Modal Reset Password -->
                                <button type="button" class="btn small" onclick="openResetModal(<?=$u['id']?>, '<?=e(addslashes($u['name']))?>', '<?=e(addslashes($u['username']))?>')" style="background:#fff4df;color:#a96908;border:1px solid #fae1ba;font-size:12px;padding:5px 8px">
                                    🔑 Reset
                                </button>

                                <!-- Tombol Toggle Aktif/Nonaktif -->
                                <?php if (!$isSelf): ?>
                                    <form method="post" style="display:inline;margin:0" onsubmit="return confirm('Apakah Anda yakin ingin <?=$isActive ? 'menonaktifkan' : 'mengaktifkan'?> akun <?=e(addslashes($u['name']))?>?');">
                                        <input type="hidden" name="csrf_token" value="<?=e(csrf_token())?>">
                                        <input type="hidden" name="action" value="toggle_active">
                                        <input type="hidden" name="user_id" value="<?=$u['id']?>">
                                        <button type="submit" class="btn small" style="<?=$isActive ? 'background:#ffeded;color:#bb3b3b;border:1px solid #f8d7d7;' : 'background:#e8f6ef;color:#16845b;border:1px solid #c4edd7;'?>font-size:12px;padding:5px 8px">
                                            <?=$isActive ? 'Nonaktifkan' : 'Aktifkan'?>
                                        </button>
                                    </form>
                                <?php endif; ?>

                                <!-- Tautan Lihat Log Aktivitas -->
                                <a href="audit.php?user_id=<?=$u['id']?>" class="btn small" style="background:#f4f7fb;color:#49677f;border:1px solid #d6e0ea;font-size:12px;padding:5px 8px" title="Lihat riwayat aktivitas pegawai ini">
                                    📋 Aktivitas
                                </a>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>

<!-- MODAL RESET PASSWORD -->
<div id="resetModal" style="display:none;position:fixed;top:0;left:0;width:100%;height:100%;background:rgba(16,42,67,0.5);z-index:999;align-items:center;justify-content:center">
    <div style="background:#fff;border-radius:12px;padding:24px;width:min(90%,420px);box-shadow:0 10px 25px rgba(0,0,0,0.2)">
        <h3 style="margin:0 0 8px;color:#102a43">Atur Ulang Kata Sandi</h3>
        <p class="muted" style="font-size:13px;margin:0 0 16px" id="resetModalUserText">
            Masukkan kata sandi baru untuk pegawai.
        </p>

        <form method="post">
            <input type="hidden" name="csrf_token" value="<?=e(csrf_token())?>">
            <input type="hidden" name="action" value="reset_password">
            <input type="hidden" name="user_id" id="resetModalUserId" value="">

            <label style="display:grid;gap:6px;font-size:13px;font-weight:600">
                Kata Sandi Baru (Min. 8 karakter) *
                <input type="password" name="new_password" id="resetNewPass" required minlength="8" placeholder="Ketik kata sandi baru">
            </label>

            <div style="display:flex;gap:10px;justify-content:flex-end;margin-top:20px">
                <button type="button" class="btn" onclick="closeResetModal()" style="background:#f4f7fb;color:#49677f;border:1px solid #d6e0ea">
                    Batal
                </button>
                <button type="submit" class="btn primary">
                    Simpan Kata Sandi Baru
                </button>
            </div>
        </form>
    </div>
</div>

<script>
function openResetModal(userId, name, username) {
    document.getElementById('resetModalUserId').value = userId;
    document.getElementById('resetModalUserText').innerHTML = 'Atur ulang kata sandi untuk: <b>' + name + '</b> (@' + username + ')';
    document.getElementById('resetNewPass').value = '';
    document.getElementById('resetModal').style.display = 'flex';
}
function closeResetModal() {
    document.getElementById('resetModal').style.display = 'none';
}
</script>

<?php require __DIR__ . '/includes/page_bottom.php'; ?>
