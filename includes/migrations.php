<?php
declare(strict_types=1);

/**
 * Otomatisasi Migrasi Skema Basis Data SIPAS-BANGDA
 * Memastikan kolom-kolom baru, tabel riwayat, dan penyesuaian peran diterapkan secara aman dan idempoten.
 */
function run_database_migrations(PDO $pdo): void {
    static $alreadyRun = false;
    if ($alreadyRun) return;
    $alreadyRun = true;

    $targetVersion = 12;

    try {
        try {
            $curVer = (int)$pdo->query("SELECT version FROM schema_migrations WHERE id = 1 LIMIT 1")->fetchColumn();
            if ($curVer >= $targetVersion) {
                return;
            }
        } catch (Throwable $ignored) {
            // Tabel schema_migrations belum ada; lanjutkan membuat tabel dan menjalankan migrasi.
        }

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS schema_migrations (
                id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
                version INT UNSIGNED NOT NULL DEFAULT 0,
                updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB;
        ");

        // 1. Kolom tambahan pada tabel surat_masuk: arahan_menteri, arahan_sekjen_wamen
        $smCols = $pdo->query("SHOW COLUMNS FROM surat_masuk")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('arahan_menteri', $smCols, true)) {
            $pdo->exec("ALTER TABLE surat_masuk ADD COLUMN arahan_menteri TEXT NULL AFTER perihal");
        }
        if (!in_array('arahan_sekjen_wamen', $smCols, true)) {
            $pdo->exec("ALTER TABLE surat_masuk ADD COLUMN arahan_sekjen_wamen TEXT NULL AFTER arahan_menteri");
        }

        // 2. Kolom tambahan pada tabel surat_keluar: nomor_nota_dinas, tanggal_nota_dinas, keterangan
        $skCols = $pdo->query("SHOW COLUMNS FROM surat_keluar")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('nomor_nota_dinas', $skCols, true)) {
            $pdo->exec("ALTER TABLE surat_keluar ADD COLUMN nomor_nota_dinas VARCHAR(180) NULL AFTER perihal");
        }
        if (!in_array('tanggal_nota_dinas', $skCols, true)) {
            $pdo->exec("ALTER TABLE surat_keluar ADD COLUMN tanggal_nota_dinas DATE NULL AFTER nomor_nota_dinas");
        }
        if (!in_array('keterangan', $skCols, true)) {
            $pdo->exec("ALTER TABLE surat_keluar ADD COLUMN keterangan TEXT NULL AFTER tanggal_nota_dinas");
        }

        // 3. Kolom tambahan pada tabel disposisi: parent_disposisi_id, tingkat_pemberi_arahan
        $dispCols = $pdo->query("SHOW COLUMNS FROM disposisi")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('parent_disposisi_id', $dispCols, true)) {
            $pdo->exec("ALTER TABLE disposisi ADD COLUMN parent_disposisi_id BIGINT UNSIGNED NULL AFTER surat_masuk_id");
        }
        if (!in_array('tingkat_pemberi_arahan', $dispCols, true)) {
            $pdo->exec("ALTER TABLE disposisi ADD COLUMN tingkat_pemberi_arahan VARCHAR(30) NOT NULL DEFAULT 'DIRJEN' AFTER parent_disposisi_id");
        }

        if (!in_array('nomor_agenda_sesditjen', $dispCols, true)) {
            $pdo->exec("ALTER TABLE disposisi ADD COLUMN nomor_agenda_sesditjen VARCHAR(100) NULL AFTER tingkat_pemberi_arahan");
        }

        // 4. Tabel sequence surat keluar per direktorat dan tahun: surat_keluar_sequences
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS surat_keluar_sequences (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                unit_code VARCHAR(50) NOT NULL,
                tahun SMALLINT UNSIGNED NOT NULL,
                last_number BIGINT UNSIGNED NOT NULL DEFAULT 0,
                updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uq_sk_seq_unit_tahun (unit_code, tahun)
            ) ENGINE=InnoDB;
        ");

        // 5. Tabel riwayat keterangan surat keluar: surat_keluar_keterangan_histories
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS surat_keluar_keterangan_histories (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                surat_keluar_id BIGINT UNSIGNED NOT NULL,
                keterangan TEXT NOT NULL,
                created_by BIGINT UNSIGNED NOT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY idx_skkh_surat (surat_keluar_id),
                CONSTRAINT fk_skkh_surat FOREIGN KEY (surat_keluar_id)
                  REFERENCES surat_keluar(id) ON UPDATE CASCADE ON DELETE CASCADE,
                CONSTRAINT fk_skkh_user FOREIGN KEY (created_by)
                  REFERENCES users(id) ON UPDATE CASCADE ON DELETE RESTRICT
            ) ENGINE=InnoDB;
        ");

        // 6. Penyelarasan peran: SUPER_ADMIN dan ADMIN_PERSURATAN
        $pdo->exec("
            INSERT IGNORE INTO roles (role_code, role_name, description, is_active) VALUES
            ('SUPER_ADMIN', 'Administrator', 'Pengelola konfigurasi, pengguna, dan sistem', 1),
            ('ADMIN_PERSURATAN', 'Petugas Persuratan ULA', 'Pencatatan surat masuk, surat keluar, disposisi, dan monitoring', 1);
        ");

        // Migrasikan pengguna yang memegang peran lama ke ADMIN_PERSURATAN
        $rolePersuratanId = (int)$pdo->query("SELECT id FROM roles WHERE role_code='ADMIN_PERSURATAN'")->fetchColumn();
        if ($rolePersuratanId > 0) {
            $oldRoles = $pdo->query("SELECT id FROM roles WHERE role_code IN ('ADMIN_DISPOSISI','ADMIN_MONITORING','VERIFIKATOR','KOORDINATOR_VIEWER')")->fetchAll(PDO::FETCH_COLUMN);
            if (!empty($oldRoles)) {
                $inOld = implode(',', array_map('intval', $oldRoles));
                $usersToMigrate = $pdo->query("SELECT DISTINCT user_id FROM user_roles WHERE role_id IN ($inOld)")->fetchAll(PDO::FETCH_COLUMN);
                $insRole = $pdo->prepare("INSERT IGNORE INTO user_roles (user_id, role_id) VALUES (?, ?)");
                foreach ($usersToMigrate as $uid) {
                    $insRole->execute([(int)$uid, $rolePersuratanId]);
                }
            }
        }

        // 7. Seeding Unit Kerja Eselon II Ditjen Bina Pembangunan Daerah (bila belum tersedia)
        $parentDitjen = (int)$pdo->query("SELECT id FROM units WHERE unit_code='DITJEN_BANGDA'")->fetchColumn();
        if (!$parentDitjen) {
            $pdo->exec("INSERT IGNORE INTO units (unit_code, unit_name, level_unit, is_active) VALUES ('DITJEN_BANGDA', 'Direktorat Jenderal Bina Pembangunan Daerah', 'ESELON_I', 1)");
            $parentDitjen = (int)$pdo->query("SELECT id FROM units WHERE unit_code='DITJEN_BANGDA'")->fetchColumn();
        }

        $eselon2Units = [
            ['SETDIT', 'Sekretariat Direktorat Jenderal', 'ESELON_II'],
            ['DIT_PEIPD', 'Direktorat Perencanaan, Evaluasi dan Informasi Pembangunan Daerah', 'ESELON_II'],
            ['DIT_SUPD1', 'Direktorat Sinkronisasi Urusan Pemerintahan Daerah I', 'ESELON_II'],
            ['DIT_SUPD2', 'Direktorat Sinkronisasi Urusan Pemerintahan Daerah II', 'ESELON_II'],
            ['DIT_SUPD3', 'Direktorat Sinkronisasi Urusan Pemerintahan Daerah III', 'ESELON_II'],
            ['DIT_SUPD4', 'Direktorat Sinkronisasi Urusan Pemerintahan Daerah IV', 'ESELON_II'],
            ['DIT_FKKPD', 'Direktorat Fasilitasi Kelembagaan dan Kepegawaian Perangkat Daerah', 'ESELON_II'],
        ];

        $insUnit = $pdo->prepare("INSERT IGNORE INTO units (parent_id, unit_code, unit_name, level_unit, is_active) VALUES (?, ?, ?, ?, 1)");
        foreach ($eselon2Units as [$uCode, $uName, $uLvl]) {
            $insUnit->execute([$parentDitjen, $uCode, $uName, $uLvl]);
        }

        // 8. Status naskah surat keluar: tambahkan DITANDATANGANI dan DISPOSISI pada CHECK constraint
        $skStatusList = "'KONSEP','DIPERIKSA','MENUNGGU_PERSETUJUAN','DISETUJUI','SUDAH_DINOMORI','DIKIRIM','DIARSIPKAN','DIBATALKAN','DITANDATANGANI','DISPOSISI','SELESAI'";
        $constraints = [
            ['surat_keluar', 'chk_sk_status', 'status'],
            ['surat_keluar_status_histories', 'chk_sksh_status', 'status_baru'],
        ];
        foreach ($constraints as [$tbl, $cname, $col]) {
            $cq = $pdo->prepare("SELECT CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = ?");
            $cq->execute([$cname]);
            $clause = (string)$cq->fetchColumn();
            if ($clause !== '' && strpos($clause, 'SELESAI') === false) {
                try {
                    $pdo->exec("ALTER TABLE $tbl DROP CONSTRAINT $cname");
                } catch (Throwable $e1) {
                    $pdo->exec("ALTER TABLE $tbl DROP CHECK $cname");
                }
                $pdo->exec("ALTER TABLE $tbl ADD CONSTRAINT $cname CHECK ($col IN ($skStatusList))");
            }
        }

        // 9. Urutan agenda surat keluar dihitung per direktorat (surat_keluar_sequences), sehingga
        //    keunikan (tahun, urutan) harus berlaku per direktorat, bukan global.
        $idxCols = $pdo->query("
            SELECT COLUMN_NAME FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'surat_keluar' AND INDEX_NAME = 'uq_surat_keluar_sequence'
            ORDER BY SEQ_IN_INDEX
        ")->fetchAll(PDO::FETCH_COLUMN);
        if ($idxCols && !in_array('unit_pengolah_id', $idxCols, true)) {
            $pdo->exec("ALTER TABLE surat_keluar DROP INDEX uq_surat_keluar_sequence");
            $pdo->exec("ALTER TABLE surat_keluar ADD UNIQUE KEY uq_surat_keluar_sequence (unit_pengolah_id, tahun_agenda, urutan_agenda)");
        }


        // 9. Kategori file Nota Dinas digunakan oleh modul Surat Internal.
        //    Tambahkan ke CHECK constraint tanpa menghapus kategori lama.
        $fileCategoryList = "'KONSEP','FINAL','NOTA_DINAS','LAMPIRAN','BUKTI_PENGIRIMAN','LAINNYA'";
        $fileCategoryQ = $pdo->prepare("SELECT CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'chk_sk_file_category'");
        $fileCategoryQ->execute();
        $fileCategoryClause = (string)$fileCategoryQ->fetchColumn();
        if ($fileCategoryClause === '') {
            $pdo->exec("ALTER TABLE surat_keluar_files ADD CONSTRAINT chk_sk_file_category CHECK (kategori_file IN ($fileCategoryList))");
        } elseif (strpos($fileCategoryClause, 'NOTA_DINAS') === false) {
            try {
                $pdo->exec("ALTER TABLE surat_keluar_files DROP CONSTRAINT chk_sk_file_category");
            } catch (Throwable $dropError) {
                $pdo->exec("ALTER TABLE surat_keluar_files DROP CHECK chk_sk_file_category");
            }
            $pdo->exec("ALTER TABLE surat_keluar_files ADD CONSTRAINT chk_sk_file_category CHECK (kategori_file IN ($fileCategoryList))");
        }

        // 10. Nomor agenda Sesditjen (SES): urutan sendiri, direset per tahun. Counter disimpan per unit_code + tahun.
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS pimpinan_agenda_sequences (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                unit_code VARCHAR(20) NOT NULL,
                tahun SMALLINT UNSIGNED NOT NULL,
                last_number BIGINT UNSIGNED NOT NULL DEFAULT 0,
                updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uq_pimpinan_seq_unit_tahun (unit_code, tahun)
            ) ENGINE=InnoDB;
        ");

        $smCols2 = $pdo->query("SHOW COLUMNS FROM surat_masuk")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('pimpinan_pemberi_arahan', $smCols2, true)) {
            $pdo->exec("ALTER TABLE surat_masuk ADD COLUMN pimpinan_pemberi_arahan VARCHAR(30) NULL AFTER sifat_surat");
        }
        if (!in_array('nomor_agenda_sesditjen', $smCols2, true)) {
            $pdo->exec("ALTER TABLE surat_masuk ADD COLUMN nomor_agenda_sesditjen VARCHAR(100) NULL AFTER pimpinan_pemberi_arahan");
        }


        // 11. Nomor disposisi surat internal (otomatis saat status naskah = DISPOSISI)
        $skCols3 = $pdo->query("SHOW COLUMNS FROM surat_keluar")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('nomor_disposisi', $skCols3, true)) {
            $pdo->exec("ALTER TABLE surat_keluar ADD COLUMN nomor_disposisi VARCHAR(100) NULL AFTER nomor_nota_dinas");
            $pdo->exec("ALTER TABLE surat_keluar ADD UNIQUE KEY uq_sk_nomor_disposisi (nomor_disposisi)");
        }
        // Nomor format lama (0001/DISP/2026) diganti ke format 0001/SET/<unit>/2026
        $pdo->exec("UPDATE surat_keluar SET nomor_disposisi = NULL WHERE nomor_disposisi LIKE '%/DISP/%'");
        // Surat internal yang sudah berstatus DISPOSISI sebelum fitur ini ada diberi nomor (urut sesuai tanggal dibuat)
        $pendingDisp = $pdo->query("SELECT id FROM surat_keluar WHERE status = 'DISPOSISI' AND (nomor_disposisi IS NULL OR nomor_disposisi = '') ORDER BY created_at ASC, id ASC")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($pendingDisp as $pendId) {
            $pdo->beginTransaction();
            try {
                ensure_nomor_disposisi_sk($pdo, (int)$pendId);
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                error_log('Nomor disposisi surat internal gagal dibuat: ' . $e->getMessage());
            }
        }

        // 12. Role baru: OPERATOR_UNIT untuk unit Eselon II menginput surat internal miliknya
        $pdo->exec("
            INSERT IGNORE INTO roles (role_code, role_name, description, is_active) VALUES
            ('OPERATOR_UNIT', 'Operator Unit Eselon II', 'Penginputan dan pemantauan surat internal milik unit Eselon II masing-masing.', 1)
        ");

        $stmtVer = $pdo->prepare("INSERT INTO schema_migrations (id, version) VALUES (1, ?) ON DUPLICATE KEY UPDATE version = VALUES(version)");
        $stmtVer->execute([$targetVersion]);

    } catch (Throwable $e) {
        error_log("Migrasi skema database gagal: " . $e->getMessage());
    }
}

