<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Jakarta');
if (getenv('SIPAS_DEBUG') !== '1') {
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
}
$config = require __DIR__ . '/../config/database.php';
$dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=%s', $config['host'], $config['port'], $config['database'], $config['charset']);

try {
    $pdo = new PDO($dsn, $config['username'], $config['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $pdo->exec("SET time_zone = '+07:00'");
} catch (PDOException $e) {
    http_response_code(500);
    exit('Koneksi database gagal. Periksa config/database.php dan pastikan MySQL aktif.');
}

$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https');

// Keamanan HTTP Headers Global
if (!headers_sent()) {
    header('X-Frame-Options: SAMEORIGIN');
    header('X-Content-Type-Options: nosniff');
    header('X-XSS-Protection: 1; mode=block');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header("Content-Security-Policy: default-src 'self' 'unsafe-inline' data:;");
    if ($isHttps) {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }
}

session_name('SIPASBANGDASESSID');
session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'secure' => $isHttps,
    'httponly' => true,
    'samesite' => 'Strict',
]);
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

// Keamanan Sesi: Batas Waktu Inaktivitas (Session Inactivity Timeout 30 Menit)
$maxInactivity = 1800; // 30 menit
if (isset($_SESSION['user']['id'])) {
    if (isset($_SESSION['last_activity']) && (time() - (int)$_SESSION['last_activity']) > $maxInactivity) {
        $uid = (int)$_SESSION['user']['id'];
        audit_log($pdo, 'SESSION_TIMEOUT', 'auth', $uid, ['reason' => 'Sesi kedaluwarsa setelah inaktivitas 30 menit']);
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $p['path'], '', $p['secure'], $p['httponly']);
        }
        session_destroy();
        header('Location: login.php?msg=timeout');
        exit;
    }
    $_SESSION['last_activity'] = time();

    // Deteksi Pembajakan Sesi (User-Agent Fingerprint Check)
    $uaHash = hash('sha256', $_SERVER['HTTP_USER_AGENT'] ?? '');
    if (isset($_SESSION['auth_ua_hash']) && !hash_equals($_SESSION['auth_ua_hash'], $uaHash)) {
        audit_log($pdo, 'SESSION_HIJACK_ATTEMPT', 'auth', (int)$_SESSION['user']['id'], ['reason' => 'User Agent berubah mencurigakan']);
        $_SESSION = [];
        session_destroy();
        header('Location: login.php?msg=invalid');
        exit;
    }

    // Pengecekan Status Aktif Akun Berkala (Setiap 2 Menit)
    $lastStatusCheck = (int)($_SESSION['last_user_status_check'] ?? 0);
    if ((time() - $lastStatusCheck) > 120) {
        $chk = $pdo->prepare('SELECT is_active, deleted_at FROM users WHERE id = ? LIMIT 1');
        $chk->execute([(int)$_SESSION['user']['id']]);
        $uRow = $chk->fetch();
        if (!$uRow || (int)$uRow['is_active'] !== 1 || $uRow['deleted_at'] !== null) {
            audit_log($pdo, 'FORCE_LOGOUT', 'auth', (int)$_SESSION['user']['id'], ['reason' => 'Akun dinonaktifkan atau dihapus saat sesi aktif']);
            $_SESSION = [];
            session_destroy();
            header('Location: login.php?msg=deactivated');
            exit;
        }
        $_SESSION['last_user_status_check'] = time();
    }
}

function e(?string $value): string {
    return htmlspecialchars($value ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function csrf_token(): string {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function verify_csrf(): void {
    $token = $_POST['csrf_token'] ?? '';
    if (!is_string($token) || !hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
        http_response_code(419);
        exit('Sesi formulir tidak valid atau kedaluwarsa. Silakan kembali dan coba lagi.');
    }
}

function is_logged_in(): bool {
    return isset($_SESSION['user']['id']);
}

function require_login(): void {
    if (!is_logged_in()) {
        header('Location: login.php');
        exit;
    }
}

function has_role(string $roleCode): bool {
    return in_array($roleCode, $_SESSION['user']['roles'] ?? [], true);
}

function has_any_role(array $roles): bool {
    foreach ($roles as $role) {
        if (has_role($role)) {
            return true;
        }
    }
    return false;
}

function is_operator_unit(): bool {
    return has_role('OPERATOR_UNIT') && !has_any_role(['SUPER_ADMIN', 'ADMIN_PERSURATAN']);
}

function user_unit_id(): int {
    return (int)($_SESSION['user']['unit_id'] ?? 0);
}

function require_super_admin(): void {
    require_login();
    if (!has_role('SUPER_ADMIN')) {
        http_response_code(403);
        exit('Akses ditolak. Halaman ini hanya untuk Super Admin.');
    }
}


function require_role_any(array $roles): void {
    require_login();
    foreach ($roles as $role) { if (has_role($role)) return; }
    http_response_code(403); exit('Akses ditolak. Peran Anda tidak memiliki kewenangan untuk fitur ini.');
}
function audit_log(PDO $pdo, string $action, string $entity, ?int $id, array $new = [], array $old = []): void {
    $stmt = $pdo->prepare('INSERT INTO audit_logs (user_id,action,entity_type,entity_id,old_values,new_values,ip_address,user_agent) VALUES (?,?,?,?,?,?,?,?)');
    $stmt->execute([$_SESSION['user']['id'] ?? null,$action,$entity,$id,$old ? json_encode($old,JSON_UNESCAPED_UNICODE) : null,$new ? json_encode($new,JSON_UNESCAPED_UNICODE) : null,$_SERVER['REMOTE_ADDR'] ?? null,substr($_SERVER['HTTP_USER_AGENT'] ?? '',0,500)]);
}
function redirect_with(string $url, string $key, string $message): never {
    $_SESSION['flash'][$key]=$message; header('Location: '.$url); exit;
}
function flash_message(string $key): string {
    $v=$_SESSION['flash'][$key] ?? ''; unset($_SESSION['flash'][$key]); return (string)$v;
}
function generate_agenda_sm(PDO $pdo): array {
    $year = (int)date('Y');
    $kind = 'SM';
    $stmt = $pdo->prepare('INSERT INTO nomor_agenda_sequences (jenis_agenda, tahun, last_number) VALUES (?, ?, 0) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)');
    $stmt->execute([$kind, $year]);
    $q = $pdo->prepare('SELECT id, last_number FROM nomor_agenda_sequences WHERE jenis_agenda = ? AND tahun = ? FOR UPDATE');
    $q->execute([$kind, $year]);
    $row = $q->fetch();
    $next = (int)$row['last_number'] + 1;
    $u = $pdo->prepare('UPDATE nomor_agenda_sequences SET last_number = ? WHERE id = ?');
    $u->execute([$next, $row['id']]);
    $agenda = sprintf('%04d/L/%d', $next, $year);
    return [$agenda, $year, $next];
}

function generate_agenda_sk(PDO $pdo, string $unitCode = 'BANGDA'): array {
    $year = (int)date('Y');
    $singkat = unit_singkatan($unitCode);
    $code = strtoupper(preg_replace('/[^A-Za-z0-9_]/', '', $singkat)) ?: 'BANGDA';
    $stmt = $pdo->prepare('INSERT INTO surat_keluar_sequences (unit_code, tahun, last_number) VALUES (?, ?, 0) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)');
    $stmt->execute([$code, $year]);
    $q = $pdo->prepare('SELECT id, last_number FROM surat_keluar_sequences WHERE unit_code = ? AND tahun = ? FOR UPDATE');
    $q->execute([$code, $year]);
    $row = $q->fetch();
    $next = (int)$row['last_number'] + 1;
    $u = $pdo->prepare('UPDATE surat_keluar_sequences SET last_number = ? WHERE id = ?');
    $u->execute([$next, $row['id']]);
    $agenda = sprintf('%04d/%s/%d', $next, $code, $year);
    return [$agenda, $year, $next];
}

function generate_agenda(PDO $pdo, string $kind, string $unitCode = ''): array {
    if (strtoupper($kind) === 'SK') {
        return generate_agenda_sk($pdo, $unitCode ?: 'BANGDA');
    }
    return generate_agenda_sm($pdo);
}
/**
 * Ambil nomor urut berikutnya dari counter per kode + tahun (tabel pimpinan_agenda_sequences).
 * Harus dipanggil di dalam transaksi aktif: counter dikunci (FOR UPDATE) sampai commit,
 * dan bila transaksi di-rollback nomor tidak terpakai sehingga urutan tidak berlubang.
 */
function next_pimpinan_sequence(PDO $pdo, string $code, int $year): int {
    if (!$pdo->inTransaction()) {
        throw new LogicException('Nomor urut harus dibuat di dalam transaksi.');
    }
    $ins = $pdo->prepare('INSERT INTO pimpinan_agenda_sequences (unit_code, tahun, last_number) VALUES (?, ?, 0) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)');
    $ins->execute([$code, $year]);
    $q = $pdo->prepare('SELECT id, last_number FROM pimpinan_agenda_sequences WHERE unit_code = ? AND tahun = ? FOR UPDATE');
    $q->execute([$code, $year]);
    $row = $q->fetch();
    $next = (int)$row['last_number'] + 1;
    $pdo->prepare('UPDATE pimpinan_agenda_sequences SET last_number = ? WHERE id = ?')->execute([$next, $row['id']]);
    return $next;
}

/**
 * Nomor agenda Sesditjen - otomatis, format 0001/SET/L/2026, urutan sendiri per tahun (kode SES).
 * (Nomor agenda Dirjen sama dengan Nomor Agenda surat/ULA, 0001/L/2026, dibuat oleh generate_agenda_sm().)
 */
function generate_agenda_sesditjen(PDO $pdo): string {
    $year = (int)date('Y');
    $next = next_pimpinan_sequence($pdo, 'SES', $year);
    return sprintf('%04d/SET/L/%d', $next, $year);
}

/**
 * Kembalikan nomor agenda Sesditjen milik surat masuk; buat baru hanya bila surat belum punya.
 * Nomor yang sudah terbentuk tidak pernah diganti (satu surat = satu nomor Sesditjen).
 */
function ensure_agenda_sesditjen(PDO $pdo, int $suratMasukId): string {
    $q = $pdo->prepare('SELECT nomor_agenda_sesditjen FROM surat_masuk WHERE id = ? FOR UPDATE');
    $q->execute([$suratMasukId]);
    $existing = $q->fetchColumn();
    if ($existing === false) {
        throw new RuntimeException('Surat eksternal tidak ditemukan.');
    }
    if ($existing !== null && trim((string)$existing) !== '') {
        return (string)$existing;
    }
    $no = generate_agenda_sesditjen($pdo);
    $pdo->prepare('UPDATE surat_masuk SET nomor_agenda_sesditjen = ? WHERE id = ?')->execute([$no, $suratMasukId]);
    return $no;
}

/** Singkatan unit kerja dari kode unit: BANGDA_SUPD 1 / DIT_SUPD1 -> SUPD1 */
function unit_singkatan(?string $unitCode): string {
    $s = strtoupper(preg_replace('/^(BANGDA_|DIT_)/i', '', (string)$unitCode));
    $s = preg_replace('/\s+/', '', (string)$s);
    return $s !== '' ? $s : 'UNIT';
}

/**
 * Nomor disposisi surat internal (Nota Dinas): dibuat otomatis saat status naskah menjadi DISPOSISI.
 * Format 0001/SET/<singkatan unit kerja>/2026 (mis. 0001/SET/SUPD1/2026), urutan sendiri per unit kerja
 * dan per tahun (counter kode DSK_<singkatan>). Nomor yang sudah terbentuk tidak diganti, dan tidak
 * dihapus bila status berubah lagi; nomor yang sama tampil kembali bila status kembali ke DISPOSISI.
 * Mengembalikan null bila status surat bukan DISPOSISI. Harus dipanggil di dalam transaksi aktif.
 */
function ensure_nomor_disposisi_sk(PDO $pdo, int $suratKeluarId): ?string {
    $q = $pdo->prepare('SELECT status, nomor_disposisi, unit_pengolah_id FROM surat_keluar WHERE id = ? FOR UPDATE');
    $q->execute([$suratKeluarId]);
    $row = $q->fetch();
    if (!$row) {
        throw new RuntimeException('Surat internal tidak ditemukan.');
    }
    if ($row['status'] !== 'DISPOSISI') {
        return null;
    }
    if ($row['nomor_disposisi'] !== null && trim((string)$row['nomor_disposisi']) !== '') {
        return (string)$row['nomor_disposisi'];
    }
    $qu = $pdo->prepare('SELECT unit_code FROM units WHERE id = ?');
    $qu->execute([$row['unit_pengolah_id']]);
    $singkat = unit_singkatan($qu->fetchColumn() ?: '');

    $year = (int)date('Y');
    $next = next_pimpinan_sequence($pdo, substr('DSK_' . $singkat, 0, 20), $year);
    $no = sprintf('%04d/SET/%s/%d', $next, $singkat, $year);
    $pdo->prepare('UPDATE surat_keluar SET nomor_disposisi = ? WHERE id = ?')->execute([$no, $suratKeluarId]);
    return $no;
}

function romawi(int $n): string {
    $map=[1000=>'M',900=>'CM',500=>'D',400=>'CD',100=>'C',90=>'XC',50=>'L',40=>'XL',10=>'X',9=>'IX',5=>'V',4=>'IV',1=>'I']; $out='';
    foreach($map as $v=>$r){while($n >= $v){$out.=$r;$n-=$v;}} return $out;
}
function status_text(string $s): string {
    $m=['DITERIMA'=>'Diterima','DIVERIFIKASI'=>'Diverifikasi','MENUNGGU_DISPOSISI'=>'Menunggu disposisi','DIDISPOSISIKAN'=>'Didisposisikan','DALAM_TINDAK_LANJUT'=>'Dalam tindak lanjut','MENUNGGU_VERIFIKASI'=>'Menunggu verifikasi','SELESAI'=>'Selesai','DITUTUP'=>'Ditutup','DIBATALKAN'=>'Dibatalkan','KONSEP'=>'Konsep','DIPERIKSA'=>'Diperiksa','MENUNGGU_PERSETUJUAN'=>'Menunggu persetujuan','DISETUJUI'=>'Disetujui','SUDAH_DINOMORI'=>'Sudah dinomori','DIKIRIM'=>'Dikirim','DIARSIPKAN'=>'Diarsipkan','DITANDATANGANI'=>'Ditandatangani','DISPOSISI'=>'Disposisi','SELESAI'=>'Selesai','BELUM_DIDISTRIBUSIKAN'=>'Belum didistribusikan','DIDISTRIBUSIKAN'=>'Didistribusikan','DITERIMA'=>'Diterima','DALAM_PROSES'=>'Dalam proses','MENUNGGU_VERIFIKASI'=>'Menunggu verifikasi']; return $m[$s]??ucwords(strtolower(str_replace('_',' ',$s)));
}

/**
 * Pilihan Status Naskah surat keluar: Diperiksa, Ditandatangani, Disposisi.
 * Status lama (Konsep, Dikirim, dst.) tidak ditawarkan lagi, tetapi bila surat yang sedang
 * dibuka masih memakai status lama, status itu ikut ditampilkan agar tidak berubah diam-diam.
 */
function sk_status_options(?string $current = null): array {
    $opts = ['DIPERIKSA', 'DITANDATANGANI', 'DISPOSISI'];
    if ($current !== null && $current !== '' && !in_array($current, $opts, true)) {
        $opts[] = $current;
    }
    return $opts;
}

require_once __DIR__ . '/notifications.php';
require_once __DIR__ . '/migrations.php';

try {
    run_database_migrations($pdo);
} catch (Throwable $e) {
    error_log('Database migration error: ' . $e->getMessage());
}

// Pengingat otomatis di latar belakang saat pengguna aktif (throttle setiap 5 menit)
if (is_logged_in()) {
    $lastCheck = $_SESSION['last_reminder_check'] ?? 0;
    if ((time() - (int)$lastCheck) > 300) {
        try {
            check_and_generate_reminders($pdo, (int)$_SESSION['user']['id']);
            $_SESSION['last_reminder_check'] = time();
        } catch (Throwable $e) {
            error_log('Pemeriksaan pengingat otomatis gagal: ' . $e->getMessage());
        }
    }
}
