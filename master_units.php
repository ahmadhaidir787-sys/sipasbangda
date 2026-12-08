<?php
declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';
require_super_admin();

$title = 'Master Unit';
$active = 'master_units';
$notice = flash_message('ok');
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $code = strtoupper(trim($_POST['unit_code'] ?? ''));
    $name = trim($_POST['unit_name'] ?? '');
    $level = $_POST['level_unit'] ?? '';
    $parent = (int)($_POST['parent_id'] ?? 0);

    $allowedLevels = ['ESELON_I', 'ESELON_II', 'INTERNAL', 'EKSTERNAL', 'LAINNYA'];
    if ($code === '' || $name === '' || !in_array($level, $allowedLevels, true)) {
        $error = 'Kode, nama, dan tingkatan unit wajib diisi dengan benar.';
    } else {
        try {
            $st = $pdo->prepare(
                'INSERT INTO units (parent_id, unit_code, unit_name, level_unit, is_active) VALUES (?, ?, ?, ?, 1)'
            );
            $st->execute([$parent ?: null, $code, $name, $level]);
            $id = (int)$pdo->lastInsertId();

            audit_log($pdo, 'CREATE', 'units', $id, [
                'unit_code' => $code,
                'unit_name' => $name,
            ]);
            redirect_with('master_units.php', 'ok', 'Unit berhasil ditambahkan.');
        } catch (Throwable $e) {
            $error = 'Gagal menambah unit. Kode unit mungkin sudah digunakan.';
        }
    }
}

$parents = $pdo->query('SELECT id, unit_name FROM units WHERE is_active = 1 ORDER BY unit_name')->fetchAll();
$rows = $pdo->query(
    'SELECT u.*, p.unit_name AS parent_name
     FROM units u
     LEFT JOIN units p ON p.id = u.parent_id
     ORDER BY u.level_unit, u.unit_name'
)->fetchAll();

require __DIR__ . '/includes/page_top.php';
?>

<h1>Master Unit Organisasi</h1>
<p class="muted">Master unit Eselon I/II dan unit internal yang menjadi objek monitoring. Unit tujuan tidak dibuatkan akun aplikasi.</p>

<?php if ($notice): ?>
    <div class="notice"><?= e($notice) ?></div>
<?php endif; ?>
<?php if ($error): ?>
    <div class="notice err"><?= e($error) ?></div>
<?php endif; ?>

<section class="panel pad">
    <h2>Tambah unit</h2>
    <form method="post">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <div class="form-grid">
            <label>
                Kode unit *
                <input name="unit_code" required maxlength="30">
            </label>
            <label>
                Nama unit *
                <input name="unit_name" required maxlength="180">
            </label>
            <label>
                Tingkatan
                <select name="level_unit">
                    <option value="ESELON_I">Eselon I</option>
                    <option value="ESELON_II">Eselon II</option>
                    <option value="INTERNAL">Internal</option>
                    <option value="EKSTERNAL">Eksternal</option>
                    <option value="LAINNYA">Lainnya</option>
                </select>
            </label>
            <label>
                Unit induk
                <select name="parent_id">
                    <option value="">Tanpa induk</option>
                    <?php foreach ($parents as $p): ?>
                        <option value="<?= (int)$p['id'] ?>"><?= e($p['unit_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
        </div>
        <p><button class="btn primary">Tambah unit</button></p>
    </form>
</section>

<section class="panel pad" style="margin-top:18px">
    <h2>Daftar unit</h2>
    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>Kode</th>
                    <th>Nama unit</th>
                    <th>Tingkatan</th>
                    <th>Unit induk</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($rows as $r): ?>
                    <tr>
                        <td><?= e($r['unit_code']) ?></td>
                        <td><?= e($r['unit_name']) ?></td>
                        <td><?= e($r['level_unit']) ?></td>
                        <td><?= e($r['parent_name'] ?? '-') ?></td>
                        <td><?= $r['is_active'] ? 'Aktif' : 'Nonaktif' ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>

<?php require __DIR__ . '/includes/page_bottom.php'; ?>
