<?php
declare(strict_types=1);

/**
 * Modul Notifikasi dan Pengingat Otomatis
 * SIPAS-BANGDA (Sistem Informasi Administrasi Persuratan Ditjen Bangda)
 */

/**
 * Menghitung jumlah notifikasi yang belum dibaca untuk seorang pengguna.
 */
function get_unread_notification_count(PDO $pdo, int $userId): int {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND read_at IS NULL');
    $stmt->execute([$userId]);
    return (int)$stmt->fetchColumn();
}

/**
 * Menghitung notifikasi mendesak (terlambat / perlu tindakan segera) yang belum dibaca.
 */
function get_urgent_notification_count(PDO $pdo, int $userId): int {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND read_at IS NULL AND (title LIKE '%[TERLAMBAT]%' OR title LIKE '%[MENDEKATI BATAS WAKTU]%')");
    $stmt->execute([$userId]);
    return (int)$stmt->fetchColumn();
}

/**
 * Membuat notifikasi baru dengan perlindungan anti-duplikasi harian (idempotent).
 */
function create_notification_if_not_exists(
    PDO $pdo,
    int $userId,
    string $title,
    string $message,
    ?string $entityType = null,
    ?int $entityId = null
): bool {
    // Cek apakah notifikasi yang sama untuk entitas dan user ini sudah dibuat pada hari ini
    $chk = $pdo->prepare('SELECT id FROM notifications WHERE user_id = ? AND entity_type <=> ? AND entity_id <=> ? AND title = ? AND DATE(created_at) = CURDATE() LIMIT 1');
    $chk->execute([$userId, $entityType, $entityId, $title]);
    if ($chk->fetch()) {
        return false;
    }

    $ins = $pdo->prepare('INSERT INTO notifications (user_id, title, message, entity_type, entity_id, created_at) VALUES (?, ?, ?, ?, ?, NOW())');
    $ins->execute([$userId, $title, $message, $entityType, $entityId]);
    return true;
}

/**
 * Mengirim notifikasi manual dari admin ke user tertentu.
 */
function create_manual_notification(
    PDO $pdo,
    int $targetUserId,
    string $title,
    string $message,
    ?string $entityType = null,
    ?int $entityId = null
): int {
    $ins = $pdo->prepare('INSERT INTO notifications (user_id, title, message, entity_type, entity_id, created_at) VALUES (?, ?, ?, ?, ?, NOW())');
    $ins->execute([$targetUserId, $title, $message, $entityType, $entityId]);
    return (int)$pdo->lastInsertId();
}

/**
 * Mengambil daftar user ID berdasarkan role_code aktif.
 */
function get_active_users_by_roles(PDO $pdo, array $roleCodes): array {
    if (!$roleCodes) {
        return [];
    }
    $in = implode(',', array_fill(0, count($roleCodes), '?'));
    $stmt = $pdo->prepare("
        SELECT DISTINCT u.id
        FROM users u
        INNER JOIN user_roles ur ON ur.user_id = u.id
        INNER JOIN roles r ON r.id = ur.role_id
        WHERE u.is_active = 1
          AND u.deleted_at IS NULL
          AND r.role_code IN ($in)
    ");
    $stmt->execute($roleCodes);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * Menandai satu notifikasi sudah dibaca.
 */
function mark_notification_read(PDO $pdo, int $notificationId, int $userId): bool {
    $stmt = $pdo->prepare('UPDATE notifications SET read_at = NOW() WHERE id = ? AND user_id = ? AND read_at IS NULL');
    $stmt->execute([$notificationId, $userId]);
    return $stmt->rowCount() > 0;
}

/**
 * Menandai satu notifikasi kembali belum dibaca.
 */
function mark_notification_unread(PDO $pdo, int $notificationId, int $userId): bool {
    $stmt = $pdo->prepare('UPDATE notifications SET read_at = NULL WHERE id = ? AND user_id = ?');
    $stmt->execute([$notificationId, $userId]);
    return $stmt->rowCount() > 0;
}

/**
 * Menandai seluruh notifikasi seorang pengguna sudah dibaca.
 */
function mark_all_notifications_read(PDO $pdo, int $userId): int {
    $stmt = $pdo->prepare('UPDATE notifications SET read_at = NOW() WHERE user_id = ? AND read_at IS NULL');
    $stmt->execute([$userId]);
    return $stmt->rowCount();
}

/**
 * Menghapus satu notifikasi milik user.
 */
function delete_notification(PDO $pdo, int $notificationId, int $userId): bool {
    $stmt = $pdo->prepare('DELETE FROM notifications WHERE id = ? AND user_id = ?');
    $stmt->execute([$notificationId, $userId]);
    return $stmt->rowCount() > 0;
}

/**
 * Menghapus semua notifikasi yang sudah dibaca untuk seorang pengguna.
 */
function delete_read_notifications(PDO $pdo, int $userId): int {
    $stmt = $pdo->prepare('DELETE FROM notifications WHERE user_id = ? AND read_at IS NOT NULL');
    $stmt->execute([$userId]);
    return $stmt->rowCount();
}

/**
 * Menentukan tautan tujuan dokumen berdasarkan entity_type dan entity_id.
 */
function get_notification_target_url(?string $entityType, ?int $entityId): ?string {
    if (!$entityType || !$entityId) {
        return null;
    }
    switch (strtoupper($entityType)) {
        case 'DISPOSISI_TUJUAN':
            return 'monitoring.php?q=' . $entityId;
        case 'DISPOSISI':
            return 'disposisi.php?id=' . $entityId;
        case 'SURAT_MASUK':
            return 'surat_masuk.php?q=' . $entityId;
        case 'SURAT_KELUAR':
            return 'surat_keluar.php?q=' . $entityId;
        case 'VERIFIKASI':
            return 'verifikasi.php';
        default:
            return null;
    }
}

/**
 * Menentukan badge warna dan label kategori dari judul / entity_type notifikasi.
 */
function get_notification_badge(string $title, ?string $entityType): array {
    if (str_contains($title, '[TERLAMBAT]')) {
        return ['Terlambat', 'red'];
    }
    if (str_contains($title, '[MENDEKATI BATAS WAKTU]')) {
        return ['Jatuh Tempo', 'amber'];
    }
    if (str_contains($title, '[PERLU DISPOSISI]')) {
        return ['Perlu Disposisi', 'blue'];
    }
    if (str_contains($title, '[MENUNGGU PERSETUJUAN]') || str_contains($title, '[PERLU VERIFIKASI]')) {
        return ['Persetujuan', 'blue'];
    }
    if ($entityType === 'SURAT_MASUK') {
        return ['Surat Eksternal', 'blue'];
    }
    if ($entityType === 'SURAT_KELUAR') {
        return ['Surat Internal', 'blue'];
    }
    if ($entityType === 'DISPOSISI' || $entityType === 'DISPOSISI_TUJUAN') {
        return ['Disposisi', 'amber'];
    }
    return ['Informasi', 'blue'];
}

/**
 * Mengambil daftar notifikasi untuk pengguna dengan filter tertentu.
 */
function get_user_notifications(PDO $pdo, int $userId, string $filter = 'all', int $limit = 100): array {
    $sql = 'SELECT id, user_id, title, message, entity_type, entity_id, read_at, created_at FROM notifications WHERE user_id = ?';
    $params = [$userId];

    switch ($filter) {
        case 'unread':
            $sql .= ' AND read_at IS NULL';
            break;
        case 'overdue':
            $sql .= " AND title LIKE '%[TERLAMBAT]%'";
            break;
        case 'due_soon':
            $sql .= " AND title LIKE '%[MENDEKATI BATAS WAKTU]%'";
            break;
        case 'disposisi':
            $sql .= " AND (entity_type IN ('DISPOSISI','DISPOSISI_TUJUAN') OR title LIKE '%Disposisi%')";
            break;
        case 'surat_masuk':
            $sql .= " AND (entity_type = 'SURAT_MASUK' OR title LIKE '%Surat Eksternal%' OR title LIKE '%Surat Masuk%')";
            break;
        case 'surat_keluar':
            $sql .= " AND (entity_type = 'SURAT_KELUAR' OR title LIKE '%Surat Internal%' OR title LIKE '%Surat Keluar%')";
            break;
        default:
            // 'all': no extra filter
            break;
    }

    $sql .= ' ORDER BY (read_at IS NULL) DESC, created_at DESC LIMIT ' . (int)$limit;
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

/**
 * ENGINE PENGINGAT OTOMATIS (Automatic Reminder Engine)
 * Memeriksa seluruh kondisi tenggat waktu dan alur administrasi:
 * 1. Disposisi tujuan yang telah melewati batas waktu (TERLAMBAT / Overdue)
 * 2. Disposisi tujuan yang mendekati batas waktu (H-3 s.d. Hari-H)
 * 3. Surat masuk yang belum didisposisikan (> 24 jam)
 * 4. Surat keluar yang menunggu pemeriksaan / persetujuan (> 24 jam)
 *
 * Mengembalikan ringkasan statistik proses pengingat.
 */
function check_and_generate_reminders(PDO $pdo, ?int $onlyForUserId = null): array {
    $createdCount = 0;
    $overdueItems = 0;
    $dueSoonItems = 0;
    $pendingDisposisiItems = 0;
    $pendingReviewItems = 0;

    // Ambil kelompok user penerima notifikasi berdasarkan dua role utama (SUPER_ADMIN & ADMIN_PERSURATAN)
    $ulaUsers         = get_active_users_by_roles($pdo, ['SUPER_ADMIN', 'ADMIN_PERSURATAN']);
    $monitoringUsers  = $ulaUsers;
    $disposisiUsers   = $ulaUsers;
    $verifikatorUsers = $ulaUsers;

    // Jika filter hanya untuk user tertentu, saring penerima
    if ($onlyForUserId !== null) {
        $monitoringUsers = in_array($onlyForUserId, $monitoringUsers, true) ? [$onlyForUserId] : [];
        $disposisiUsers  = in_array($onlyForUserId, $disposisiUsers, true) ? [$onlyForUserId] : [];
        $verifikatorUsers = in_array($onlyForUserId, $verifikatorUsers, true) ? [$onlyForUserId] : [];
    }

    // =========================================================================
    // 1. DISPOSISI TERLAMBAT (OVERDUE)
    // Kondisi: batas_waktu < hari ini dan status belum selesai/ditutup/dibatalkan
    // =========================================================================
    if (!empty($monitoringUsers)) {
        $sqlOverdue = "
            SELECT 
                dt.id AS target_id,
                dt.batas_waktu,
                dt.status AS status_target,
                u.unit_name,
                sm.id AS surat_masuk_id,
                sm.nomor_agenda,
                sm.perihal,
                DATEDIFF(CURDATE(), dt.batas_waktu) AS hari_terlambat
            FROM disposisi_tujuan dt
            INNER JOIN disposisi d ON d.id = dt.disposisi_id
            INNER JOIN surat_masuk sm ON sm.id = d.surat_masuk_id
            INNER JOIN units u ON u.id = dt.unit_id
            WHERE dt.batas_waktu IS NOT NULL
              AND dt.batas_waktu < CURDATE()
              AND dt.status NOT IN ('SELESAI', 'DITUTUP', 'DIBATALKAN')
              AND d.status = 'AKTIF'
            ORDER BY dt.batas_waktu ASC
        ";
        $stmtOverdue = $pdo->query($sqlOverdue);
        $overdueRows = $stmtOverdue->fetchAll();
        $overdueItems = count($overdueRows);

        foreach ($overdueRows as $row) {
            $tglDeadline = date('d-m-Y', strtotime($row['batas_waktu']));
            $hariTelat = (int)$row['hari_terlambat'];
            $title = sprintf('[TERLAMBAT] Disposisi %s - Agenda %s', $row['unit_name'], $row['nomor_agenda']);
            $message = sprintf(
                'Tenggat waktu tindak lanjut pada surat agenda %s telah TERLEWATI %d hari (Batas: %s). Unit tujuan: %s. Perihal: "%s". Segera lakukan konfirmasi atau pembaruan monitoring.',
                $row['nomor_agenda'],
                $hariTelat,
                $tglDeadline,
                $row['unit_name'],
                $row['perihal']
            );

            foreach ($monitoringUsers as $uid) {
                if (create_notification_if_not_exists($pdo, $uid, $title, $message, 'DISPOSISI_TUJUAN', (int)$row['target_id'])) {
                    $createdCount++;
                }
            }
        }
    }

    // =========================================================================
    // 2. DISPOSISI MENDEKATI BATAS WAKTU (H-3 s.d. Hari-H)
    // =========================================================================
    if (!empty($monitoringUsers)) {
        $sqlDueSoon = "
            SELECT 
                dt.id AS target_id,
                dt.batas_waktu,
                dt.status AS status_target,
                u.unit_name,
                sm.id AS surat_masuk_id,
                sm.nomor_agenda,
                sm.perihal,
                DATEDIFF(dt.batas_waktu, CURDATE()) AS sisa_hari
            FROM disposisi_tujuan dt
            INNER JOIN disposisi d ON d.id = dt.disposisi_id
            INNER JOIN surat_masuk sm ON sm.id = d.surat_masuk_id
            INNER JOIN units u ON u.id = dt.unit_id
            WHERE dt.batas_waktu IS NOT NULL
              AND dt.batas_waktu >= CURDATE()
              AND dt.batas_waktu <= DATE_ADD(CURDATE(), INTERVAL 3 DAY)
              AND dt.status NOT IN ('SELESAI', 'DITUTUP', 'DIBATALKAN')
              AND d.status = 'AKTIF'
            ORDER BY dt.batas_waktu ASC
        ";
        $stmtDueSoon = $pdo->query($sqlDueSoon);
        $dueSoonRows = $stmtDueSoon->fetchAll();
        $dueSoonItems = count($dueSoonRows);

        foreach ($dueSoonRows as $row) {
            $tglDeadline = date('d-m-Y', strtotime($row['batas_waktu']));
            $sisaHari = (int)$row['sisa_hari'];
            $waktuTeks = ($sisaHari === 0) ? 'HARI INI' : ($sisaHari . ' hari lagi');
            $title = sprintf('[MENDEKATI BATAS WAKTU] Disposisi %s - Agenda %s', $row['unit_name'], $row['nomor_agenda']);
            $message = sprintf(
                'Batas waktu tindak lanjut disposisi jatuh pada %s (%s). Unit: %s. Agenda: %s. Perihal: "%s". Pastikan perkembangan tindak lanjut dipantau.',
                $tglDeadline,
                $waktuTeks,
                $row['unit_name'],
                $row['nomor_agenda'],
                $row['perihal']
            );

            foreach ($monitoringUsers as $uid) {
                if (create_notification_if_not_exists($pdo, $uid, $title, $message, 'DISPOSISI_TUJUAN', (int)$row['target_id'])) {
                    $createdCount++;
                }
            }
        }
    }

    // =========================================================================
    // 3. SURAT MASUK MENUNGGU DISPOSISI (> 1 HARI SEJAK DITERIMA)
    // =========================================================================
    if (!empty($disposisiUsers)) {
        $sqlPendingSM = "
            SELECT 
                sm.id,
                sm.nomor_agenda,
                sm.perihal,
                sm.asal_nama,
                sm.tanggal_terima,
                DATEDIFF(NOW(), sm.tanggal_terima) AS lama_hari
            FROM surat_masuk sm
            WHERE sm.status IN ('DITERIMA', 'MENUNGGU_DISPOSISI')
              AND sm.perlu_tindak_lanjut = 1
              AND sm.tanggal_terima <= DATE_SUB(NOW(), INTERVAL 1 DAY)
            ORDER BY sm.tanggal_terima ASC
        ";
        $stmtPendingSM = $pdo->query($sqlPendingSM);
        $pendingSMRows = $stmtPendingSM->fetchAll();
        $pendingDisposisiItems = count($pendingSMRows);

        foreach ($pendingSMRows as $row) {
            $tglTerima = date('d-m-Y H:i', strtotime($row['tanggal_terima']));
            $lamaHari = (int)$row['lama_hari'];
            $title = sprintf('[PERLU DISPOSISI] Surat Eksternal %s', $row['nomor_agenda']);
            $message = sprintf(
                'Surat eksternal dari %s perihal "%s" telah diterima sejak %s (%d hari lalu) dan belum dibuatkan disposisi pimpinan.',
                $row['asal_nama'],
                $row['perihal'],
                $tglTerima,
                $lamaHari
            );

            foreach ($disposisiUsers as $uid) {
                if (create_notification_if_not_exists($pdo, $uid, $title, $message, 'SURAT_MASUK', (int)$row['id'])) {
                    $createdCount++;
                }
            }
        }
    }

    // =========================================================================
    // 4. SURAT KELUAR MENUNGGU VERIFIKASI / PERSETUJUAN (> 1 HARI)
    // =========================================================================
    if (!empty($verifikatorUsers)) {
        $sqlPendingSK = "
            SELECT 
                sk.id,
                sk.nomor_agenda,
                sk.perihal,
                sk.tujuan_nama,
                sk.status,
                sk.created_at,
                DATEDIFF(NOW(), sk.created_at) AS lama_hari
            FROM surat_keluar sk
            WHERE sk.status IN ('DIPERIKSA', 'MENUNGGU_PERSETUJUAN')
              AND sk.created_at <= DATE_SUB(NOW(), INTERVAL 1 DAY)
            ORDER BY sk.created_at ASC
        ";
        $stmtPendingSK = $pdo->query($sqlPendingSK);
        $pendingSKRows = $stmtPendingSK->fetchAll();
        $pendingReviewItems = count($pendingSKRows);

        foreach ($pendingSKRows as $row) {
            $lamaHari = (int)$row['lama_hari'];
            $statusTeks = ($row['status'] === 'MENUNGGU_PERSETUJUAN') ? 'persetujuan' : 'pemeriksaan verifikator';
            $title = sprintf('[MENUNGGU PERSETUJUAN] Surat Internal %s', $row['nomor_agenda']);
            $message = sprintf(
                'Konsep surat internal agenda %s tujuan %s perihal "%s" menunggu tahap %s (%d hari dalam antrean).',
                $row['nomor_agenda'],
                $row['tujuan_nama'],
                $row['perihal'],
                $statusTeks,
                $lamaHari
            );

            foreach ($verifikatorUsers as $uid) {
                if (create_notification_if_not_exists($pdo, $uid, $title, $message, 'SURAT_KELUAR', (int)$row['id'])) {
                    $createdCount++;
                }
            }
        }
    }

    return [
        'new_notifications_created' => $createdCount,
        'overdue_items'            => $overdueItems,
        'due_soon_items'           => $dueSoonItems,
        'pending_disposisi_items'  => $pendingDisposisiItems,
        'pending_review_items'     => $pendingReviewItems,
    ];
}

