-- ============================================================
-- SIPAS-BANGDA
-- Skema database awal untuk administrasi persuratan terpusat
-- Target: MySQL 8.0.16+ / MySQL 8.4, InnoDB, utf8mb4
-- Seluruh input, pembaruan, dan monitoring dilakukan oleh
-- petugas Unit Layanan Administrasi. Unit Eselon I/II adalah
-- data master/objek monitoring, bukan akun aplikasi.
-- ============================================================

CREATE DATABASE IF NOT EXISTS db_administrasi_surat
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE db_administrasi_surat;

SET NAMES utf8mb4;
SET time_zone = '+07:00';

-- ------------------------------------------------------------
-- 1. MASTER UNIT ORGANISASI
-- level_unit: ESELON_I, ESELON_II, INTERNAL, EKSTERNAL, LAINNYA
-- Unit Layanan Administrasi dicatat sebagai unit INTERNAL.
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS units (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    parent_id BIGINT UNSIGNED NULL,
    unit_code VARCHAR(30) NOT NULL,
    unit_name VARCHAR(180) NOT NULL,
    level_unit VARCHAR(20) NOT NULL,
    alamat TEXT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_units_code (unit_code),
    KEY idx_units_parent (parent_id),
    KEY idx_units_level_active (level_unit, is_active),
    CONSTRAINT fk_units_parent FOREIGN KEY (parent_id)
      REFERENCES units(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT chk_units_level CHECK (level_unit IN ('ESELON_I','ESELON_II','INTERNAL','EKSTERNAL','LAINNYA'))
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- 2. ROLE DAN PERMISSION PENGGUNA INTERNAL
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS roles (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    role_code VARCHAR(50) NOT NULL,
    role_name VARCHAR(100) NOT NULL,
    description VARCHAR(255) NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_roles_code (role_code)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS permissions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    permission_code VARCHAR(100) NOT NULL,
    permission_name VARCHAR(150) NOT NULL,
    description VARCHAR(255) NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_permissions_code (permission_code)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS role_permissions (
    role_id BIGINT UNSIGNED NOT NULL,
    permission_id BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (role_id, permission_id),
    CONSTRAINT fk_role_permissions_role FOREIGN KEY (role_id)
      REFERENCES roles(id) ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_role_permissions_permission FOREIGN KEY (permission_id)
      REFERENCES permissions(id) ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS users (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    unit_id BIGINT UNSIGNED NOT NULL,
    name VARCHAR(150) NOT NULL,
    username VARCHAR(100) NOT NULL,
    email VARCHAR(190) NULL,
    email_verified_at TIMESTAMP NULL,
    password VARCHAR(255) NOT NULL,
    remember_token VARCHAR(100) NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    last_login_at DATETIME NULL,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at TIMESTAMP NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_users_username (username),
    UNIQUE KEY uq_users_email (email),
    KEY idx_users_unit_active (unit_id, is_active),
    CONSTRAINT fk_users_unit FOREIGN KEY (unit_id)
      REFERENCES units(id) ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS user_roles (
    user_id BIGINT UNSIGNED NOT NULL,
    role_id BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, role_id),
    CONSTRAINT fk_user_roles_user FOREIGN KEY (user_id)
      REFERENCES users(id) ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_user_roles_role FOREIGN KEY (role_id)
      REFERENCES roles(id) ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- 3. MASTER KLASIFIKASI ARSIP / SURAT
-- Isi kode dan uraian harus diambil dari daftar resmi yang berlaku.
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS klasifikasi_surat (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    kode VARCHAR(50) NOT NULL,
    uraian VARCHAR(255) NOT NULL,
    keterangan TEXT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_klasifikasi_kode (kode),
    KEY idx_klasifikasi_active (is_active)
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- 4. SEQUENCE NOMOR AGENDA INTERNAL
-- Satu sequence per jenis agenda dan tahun.
-- Nomor tidak boleh dipakai ulang setelah surat dibatalkan.
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS nomor_agenda_sequences (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    jenis_agenda VARCHAR(2) NOT NULL,
    tahun SMALLINT UNSIGNED NOT NULL,
    last_number BIGINT UNSIGNED NOT NULL DEFAULT 0,
    updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_sequence_jenis_tahun (jenis_agenda, tahun),
    CONSTRAINT chk_sequence_jenis CHECK (jenis_agenda IN ('SM','SK')),
    CONSTRAINT chk_sequence_tahun CHECK (tahun BETWEEN 2000 AND 9999)
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- 5. SURAT MASUK
-- asal_unit_id boleh NULL bila pengirim belum tersedia di master unit.
-- asal_nama tetap wajib agar identitas pengirim tidak hilang.
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS surat_masuk (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    nomor_agenda VARCHAR(60) NOT NULL,
    tahun_agenda SMALLINT UNSIGNED NOT NULL,
    urutan_agenda BIGINT UNSIGNED NOT NULL,
    nomor_surat VARCHAR(180) NOT NULL,
    tanggal_surat DATE NOT NULL,
    tanggal_terima DATETIME NOT NULL,
    asal_nama VARCHAR(200) NOT NULL,
    asal_unit_id BIGINT UNSIGNED NULL,
    perihal VARCHAR(500) NOT NULL,
    ringkasan TEXT NULL,
    klasifikasi_id BIGINT UNSIGNED NULL,
    sifat_surat VARCHAR(30) NOT NULL DEFAULT 'BIASA',
    media_penerimaan VARCHAR(20) NOT NULL DEFAULT 'FISIK',
    perlu_tindak_lanjut TINYINT(1) NOT NULL DEFAULT 1,
    status VARCHAR(40) NOT NULL DEFAULT 'DITERIMA',
    duplicate_of_id BIGINT UNSIGNED NULL,
    catatan_admin TEXT NULL,
    created_by BIGINT UNSIGNED NOT NULL,
    verified_by BIGINT UNSIGNED NULL,
    verified_at DATETIME NULL,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_surat_masuk_agenda (nomor_agenda),
    UNIQUE KEY uq_surat_masuk_sequence (tahun_agenda, urutan_agenda),
    KEY idx_surat_masuk_tanggal_terima (tanggal_terima),
    KEY idx_surat_masuk_status (status),
    KEY idx_surat_masuk_asal_unit (asal_unit_id),
    KEY idx_surat_masuk_nomor_tanggal (nomor_surat, tanggal_surat),
    KEY idx_surat_masuk_perihal (perihal(191)),
    CONSTRAINT fk_sm_asal_unit FOREIGN KEY (asal_unit_id)
      REFERENCES units(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_sm_klasifikasi FOREIGN KEY (klasifikasi_id)
      REFERENCES klasifikasi_surat(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_sm_duplicate_of FOREIGN KEY (duplicate_of_id)
      REFERENCES surat_masuk(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_sm_created_by FOREIGN KEY (created_by)
      REFERENCES users(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_sm_verified_by FOREIGN KEY (verified_by)
      REFERENCES users(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT chk_sm_sifat CHECK (sifat_surat IN ('BIASA','PENTING','RAHASIA','SANGAT_RAHASIA')),
    CONSTRAINT chk_sm_media CHECK (media_penerimaan IN ('FISIK','ELEKTRONIK','LAINNYA')),
    CONSTRAINT chk_sm_status CHECK (status IN ('DITERIMA','DIVERIFIKASI','MENUNGGU_DISPOSISI','DIDISPOSISIKAN','DALAM_TINDAK_LANJUT','MENUNGGU_VERIFIKASI','SELESAI','DITUTUP','DIBATALKAN'))
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS surat_masuk_files (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    surat_masuk_id BIGINT UNSIGNED NOT NULL,
    kategori_file VARCHAR(30) NOT NULL,
    original_name VARCHAR(255) NOT NULL,
    storage_path VARCHAR(500) NOT NULL,
    mime_type VARCHAR(120) NOT NULL,
    size_bytes BIGINT UNSIGNED NOT NULL,
    sha256 CHAR(64) NULL,
    version_no SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    uploaded_by BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_sm_file_version (surat_masuk_id, kategori_file, version_no),
    KEY idx_sm_files_hash (sha256),
    CONSTRAINT fk_sm_files_surat FOREIGN KEY (surat_masuk_id)
      REFERENCES surat_masuk(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_sm_files_user FOREIGN KEY (uploaded_by)
      REFERENCES users(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT chk_sm_file_category CHECK (kategori_file IN ('SURAT_ASLI','LAMPIRAN','DISPOSISI','BUKTI_TINDAK_LANJUT','LAINNYA'))
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- 6. DISPOSISI DAN UNIT TUJUAN
-- Nama/jabatan pemberi arahan berupa teks karena pimpinan tidak
-- harus memiliki akun pada aplikasi terpusat ini.
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS disposisi (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    surat_masuk_id BIGINT UNSIGNED NOT NULL,
    nomor_disposisi VARCHAR(100) NULL,
    tanggal_disposisi DATETIME NOT NULL,
    nama_pemberi_arahan VARCHAR(150) NOT NULL,
    jabatan_pemberi_arahan VARCHAR(180) NULL,
    instruksi TEXT NOT NULL,
    batas_waktu_default DATE NULL,
    status VARCHAR(30) NOT NULL DEFAULT 'AKTIF',
    dicatat_oleh BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_disposisi_surat (surat_masuk_id),
    KEY idx_disposisi_tanggal (tanggal_disposisi),
    CONSTRAINT fk_disposisi_surat FOREIGN KEY (surat_masuk_id)
      REFERENCES surat_masuk(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_disposisi_user FOREIGN KEY (dicatat_oleh)
      REFERENCES users(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT chk_disposisi_status CHECK (status IN ('AKTIF','SELESAI','DIBATALKAN'))
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS disposisi_tujuan (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    disposisi_id BIGINT UNSIGNED NOT NULL,
    unit_id BIGINT UNSIGNED NOT NULL,
    nama_pic VARCHAR(150) NULL,
    jabatan_pic VARCHAR(180) NULL,
    instruksi_khusus TEXT NULL,
    tanggal_distribusi DATETIME NULL,
    metode_distribusi VARCHAR(30) NULL,
    nomor_bukti_distribusi VARCHAR(150) NULL,
    tanggal_konfirmasi_terima DATETIME NULL,
    batas_waktu DATE NULL,
    status VARCHAR(40) NOT NULL DEFAULT 'BELUM_DIDISTRIBUSIKAN',
    catatan TEXT NULL,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_disposisi_unit (disposisi_id, unit_id),
    KEY idx_dt_unit_status (unit_id, status),
    KEY idx_dt_deadline_status (batas_waktu, status),
    CONSTRAINT fk_dt_disposisi FOREIGN KEY (disposisi_id)
      REFERENCES disposisi(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_dt_unit FOREIGN KEY (unit_id)
      REFERENCES units(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT chk_dt_method CHECK (metode_distribusi IS NULL OR metode_distribusi IN ('SURAT_FISIK','APLIKASI_RESMI','EMAIL_DINAS','LAINNYA')),
    CONSTRAINT chk_dt_status CHECK (status IN ('BELUM_DIDISTRIBUSIKAN','DIDISTRIBUSIKAN','DITERIMA','DALAM_PROSES','MENUNGGU_VERIFIKASI','SELESAI','DITUTUP','DIBATALKAN'))
) ENGINE=InnoDB;

-- Setiap perkembangan yang diterima admin dicatat sebagai baris baru.
-- Status pada tabel disposisi_tujuan adalah status terkini (snapshot).
CREATE TABLE IF NOT EXISTS monitoring_updates (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    disposisi_tujuan_id BIGINT UNSIGNED NOT NULL,
    tanggal_informasi DATETIME NOT NULL,
    kanal_informasi VARCHAR(30) NOT NULL,
    status_sebelum VARCHAR(40) NULL,
    status_baru VARCHAR(40) NOT NULL,
    catatan TEXT NOT NULL,
    nama_pemberi_informasi VARCHAR(150) NULL,
    jabatan_pemberi_informasi VARCHAR(180) NULL,
    nomor_referensi_bukti VARCHAR(150) NULL,
    dicatat_oleh BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_mu_target_tanggal (disposisi_tujuan_id, tanggal_informasi),
    KEY idx_mu_status_tanggal (status_baru, tanggal_informasi),
    CONSTRAINT fk_mu_target FOREIGN KEY (disposisi_tujuan_id)
      REFERENCES disposisi_tujuan(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_mu_user FOREIGN KEY (dicatat_oleh)
      REFERENCES users(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT chk_mu_channel CHECK (kanal_informasi IN ('SURAT_RESMI','APLIKASI_RESMI','EMAIL_DINAS','TELEPON','RAPAT','LAINNYA')),
    CONSTRAINT chk_mu_status CHECK (status_baru IN ('BELUM_DIDISTRIBUSIKAN','DIDISTRIBUSIKAN','DITERIMA','DALAM_PROSES','MENUNGGU_VERIFIKASI','SELESAI','DITUTUP','DIBATALKAN'))
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS monitoring_update_files (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    monitoring_update_id BIGINT UNSIGNED NOT NULL,
    original_name VARCHAR(255) NOT NULL,
    storage_path VARCHAR(500) NOT NULL,
    mime_type VARCHAR(120) NOT NULL,
    size_bytes BIGINT UNSIGNED NOT NULL,
    sha256 CHAR(64) NULL,
    uploaded_by BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_muf_hash (sha256),
    CONSTRAINT fk_muf_update FOREIGN KEY (monitoring_update_id)
      REFERENCES monitoring_updates(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_muf_user FOREIGN KEY (uploaded_by)
      REFERENCES users(id) ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- 7. RIWAYAT STATUS SURAT MASUK
-- Catatan perubahan status dibuat oleh aplikasi dalam transaksi
-- yang sama dengan perubahan status pada tabel surat_masuk.
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS surat_masuk_status_histories (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    surat_masuk_id BIGINT UNSIGNED NOT NULL,
    status_lama VARCHAR(40) NULL,
    status_baru VARCHAR(40) NOT NULL,
    keterangan TEXT NULL,
    changed_by BIGINT UNSIGNED NOT NULL,
    changed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_smsh_surat_tanggal (surat_masuk_id, changed_at),
    CONSTRAINT fk_smsh_surat FOREIGN KEY (surat_masuk_id)
      REFERENCES surat_masuk(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_smsh_user FOREIGN KEY (changed_by)
      REFERENCES users(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT chk_smsh_status CHECK (status_baru IN ('DITERIMA','DIVERIFIKASI','MENUNGGU_DISPOSISI','DIDISPOSISIKAN','DALAM_TINDAK_LANJUT','MENUNGGU_VERIFIKASI','SELESAI','DITUTUP','DIBATALKAN'))
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- 8. SURAT KELUAR
-- Nomor agenda internal terpisah dari nomor surat resmi.
-- Nomor surat resmi dapat diisi setelah persetujuan/penomoran.
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS surat_keluar (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    nomor_agenda VARCHAR(60) NOT NULL,
    tahun_agenda SMALLINT UNSIGNED NOT NULL,
    urutan_agenda BIGINT UNSIGNED NOT NULL,
    nomor_surat VARCHAR(180) NULL,
    tanggal_surat DATE NULL,
    unit_pengolah_id BIGINT UNSIGNED NOT NULL,
    tujuan_nama VARCHAR(200) NOT NULL,
    tujuan_unit_id BIGINT UNSIGNED NULL,
    tujuan_alamat TEXT NULL,
    perihal VARCHAR(500) NOT NULL,
    klasifikasi_id BIGINT UNSIGNED NULL,
    sifat_surat VARCHAR(30) NOT NULL DEFAULT 'BIASA',
    status VARCHAR(40) NOT NULL DEFAULT 'KONSEP',
    nama_pejabat_penyetuju VARCHAR(150) NULL,
    jabatan_pejabat_penyetuju VARCHAR(180) NULL,
    tanggal_persetujuan DATETIME NULL,
    nama_penandatangan VARCHAR(150) NULL,
    jabatan_penandatangan VARCHAR(180) NULL,
    tanggal_kirim DATETIME NULL,
    metode_pengiriman VARCHAR(30) NULL,
    nomor_bukti_pengiriman VARCHAR(150) NULL,
    catatan_admin TEXT NULL,
    created_by BIGINT UNSIGNED NOT NULL,
    sent_recorded_by BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_surat_keluar_agenda (nomor_agenda),
    UNIQUE KEY uq_surat_keluar_sequence (tahun_agenda, urutan_agenda),
    KEY idx_sk_tanggal_status (tanggal_surat, status),
    KEY idx_sk_unit_pengolah (unit_pengolah_id),
    KEY idx_sk_tujuan_unit (tujuan_unit_id),
    KEY idx_sk_nomor_surat (nomor_surat),
    CONSTRAINT fk_sk_unit_pengolah FOREIGN KEY (unit_pengolah_id)
      REFERENCES units(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_sk_tujuan_unit FOREIGN KEY (tujuan_unit_id)
      REFERENCES units(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_sk_klasifikasi FOREIGN KEY (klasifikasi_id)
      REFERENCES klasifikasi_surat(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_sk_created_by FOREIGN KEY (created_by)
      REFERENCES users(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_sk_sent_by FOREIGN KEY (sent_recorded_by)
      REFERENCES users(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT chk_sk_sifat CHECK (sifat_surat IN ('BIASA','PENTING','RAHASIA','SANGAT_RAHASIA')),
    CONSTRAINT chk_sk_status CHECK (status IN ('KONSEP','DIPERIKSA','MENUNGGU_PERSETUJUAN','DISETUJUI','SUDAH_DINOMORI','DIKIRIM','DIARSIPKAN','DIBATALKAN')),
    CONSTRAINT chk_sk_metode CHECK (metode_pengiriman IS NULL OR metode_pengiriman IN ('SURAT_FISIK','APLIKASI_RESMI','EMAIL_DINAS','LAINNYA'))
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS surat_keluar_files (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    surat_keluar_id BIGINT UNSIGNED NOT NULL,
    kategori_file VARCHAR(30) NOT NULL,
    original_name VARCHAR(255) NOT NULL,
    storage_path VARCHAR(500) NOT NULL,
    mime_type VARCHAR(120) NOT NULL,
    size_bytes BIGINT UNSIGNED NOT NULL,
    sha256 CHAR(64) NULL,
    version_no SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    uploaded_by BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_sk_file_version (surat_keluar_id, kategori_file, version_no),
    KEY idx_sk_files_hash (sha256),
    CONSTRAINT fk_sk_files_surat FOREIGN KEY (surat_keluar_id)
      REFERENCES surat_keluar(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_sk_files_user FOREIGN KEY (uploaded_by)
      REFERENCES users(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT chk_sk_file_category CHECK (kategori_file IN ('KONSEP','FINAL','LAMPIRAN','BUKTI_PENGIRIMAN','LAINNYA'))
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS surat_keluar_status_histories (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    surat_keluar_id BIGINT UNSIGNED NOT NULL,
    status_lama VARCHAR(40) NULL,
    status_baru VARCHAR(40) NOT NULL,
    keterangan TEXT NULL,
    changed_by BIGINT UNSIGNED NOT NULL,
    changed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_sksh_surat_tanggal (surat_keluar_id, changed_at),
    CONSTRAINT fk_sksh_surat FOREIGN KEY (surat_keluar_id)
      REFERENCES surat_keluar(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_sksh_user FOREIGN KEY (changed_by)
      REFERENCES users(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT chk_sksh_status CHECK (status_baru IN ('KONSEP','DIPERIKSA','MENUNGGU_PERSETUJUAN','DISETUJUI','SUDAH_DINOMORI','DIKIRIM','DIARSIPKAN','DIBATALKAN'))
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- 9. AUDIT LOG DAN NOTIFIKASI INTERNAL
-- Audit log bersifat append-only pada level aplikasi dan privilege DB.
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS audit_logs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NULL,
    action VARCHAR(60) NOT NULL,
    entity_type VARCHAR(80) NOT NULL,
    entity_id BIGINT UNSIGNED NULL,
    old_values JSON NULL,
    new_values JSON NULL,
    ip_address VARCHAR(45) NULL,
    user_agent VARCHAR(500) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_audit_user_date (user_id, created_at),
    KEY idx_audit_entity (entity_type, entity_id),
    CONSTRAINT fk_audit_user FOREIGN KEY (user_id)
      REFERENCES users(id) ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS notifications (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    title VARCHAR(180) NOT NULL,
    message TEXT NOT NULL,
    entity_type VARCHAR(80) NULL,
    entity_id BIGINT UNSIGNED NULL,
    read_at DATETIME NULL,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_notifications_user_read (user_id, read_at, created_at),
    CONSTRAINT fk_notifications_user FOREIGN KEY (user_id)
      REFERENCES users(id) ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS app_settings (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    setting_key VARCHAR(100) NOT NULL,
    setting_value TEXT NULL,
    description VARCHAR(255) NULL,
    updated_by BIGINT UNSIGNED NULL,
    updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_app_settings_key (setting_key),
    CONSTRAINT fk_app_settings_user FOREIGN KEY (updated_by)
      REFERENCES users(id) ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- 10. DATA AWAL ROLE DAN PERMISSION
-- Buat akun pengguna pertama melalui Laravel seeder/command agar
-- password disimpan menggunakan hashing Laravel, bukan teks biasa.
-- ------------------------------------------------------------
INSERT IGNORE INTO roles (role_code, role_name, description) VALUES
('SUPER_ADMIN', 'Super Admin', 'Pengelola konfigurasi dan akses sistem'),
('ADMIN_PERSURATAN', 'Admin Persuratan', 'Pencatatan surat masuk dan surat keluar'),
('ADMIN_DISPOSISI', 'Admin Disposisi', 'Pencatatan dan distribusi disposisi'),
('ADMIN_MONITORING', 'Admin Monitoring', 'Pencatatan perkembangan tindak lanjut'),
('VERIFIKATOR', 'Verifikator/Koordinator', 'Pemeriksaan data dan hasil tindak lanjut'),
('KOORDINATOR_VIEWER', 'Koordinator/Viewer ULA', 'Melihat dashboard dan laporan internal Unit Layanan Administrasi');

INSERT IGNORE INTO permissions (permission_code, permission_name) VALUES
('dashboard.view', 'Melihat dashboard'),
('surat_masuk.view', 'Melihat surat masuk'),
('surat_masuk.create', 'Mencatat surat masuk'),
('surat_masuk.update', 'Mengubah data surat masuk'),
('surat_masuk.verify', 'Memverifikasi surat masuk'),
('surat_keluar.view', 'Melihat surat keluar'),
('surat_keluar.create', 'Mencatat surat keluar'),
('surat_keluar.update', 'Mengubah data surat keluar'),
('surat_keluar.approve_record', 'Mencatat persetujuan surat keluar'),
('disposisi.manage', 'Mengelola disposisi'),
('monitoring.manage', 'Mengelola monitoring tindak lanjut'),
('reports.view', 'Melihat laporan'),
('reports.export', 'Mengekspor laporan'),
('master.manage', 'Mengelola data master'),
('users.manage', 'Mengelola pengguna dan peran'),
('audit.view', 'Melihat audit log');

-- Pemetaan hak akses awal. Sesuaikan kembali dengan SOP dan SK penugasan.
INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r CROSS JOIN permissions p
WHERE r.role_code = 'SUPER_ADMIN';

INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
JOIN permissions p ON p.permission_code IN (
  'dashboard.view',
  'surat_masuk.view','surat_masuk.create','surat_masuk.update','surat_masuk.verify',
  'surat_keluar.view','surat_keluar.create','surat_keluar.update','surat_keluar.approve_record',
  'reports.view','reports.export'
)
WHERE r.role_code = 'ADMIN_PERSURATAN';

INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
JOIN permissions p ON p.permission_code IN (
  'dashboard.view','surat_masuk.view','disposisi.manage','reports.view'
)
WHERE r.role_code = 'ADMIN_DISPOSISI';

INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
JOIN permissions p ON p.permission_code IN (
  'dashboard.view','surat_masuk.view','monitoring.manage','reports.view'
)
WHERE r.role_code = 'ADMIN_MONITORING';

INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
JOIN permissions p ON p.permission_code IN (
  'dashboard.view','surat_masuk.view','surat_masuk.verify',
  'surat_keluar.view','reports.view','reports.export','audit.view'
)
WHERE r.role_code = 'VERIFIKATOR';

INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
JOIN permissions p ON p.permission_code IN (
  'dashboard.view','surat_masuk.view','surat_keluar.view','reports.view'
)
WHERE r.role_code = 'KOORDINATOR_VIEWER';

-- Catatan:
-- 1) Pemetaan permission awal di atas tetap harus disesuaikan
--    dengan SOP dan kewenangan yang disahkan instansi.
-- 2) Buat unit Ditjen Bangda dan Unit Layanan Administrasi terlebih
--    dahulu, lalu buat akun pengguna yang unit_id-nya menunjuk ke ULA.
-- 3) Jangan membuat akun untuk unit Eselon I/II yang hanya dipantau.
-- 4) Gunakan akun DB aplikasi dengan hak minimum; akun migrasi/admin
--    DB dipisahkan dari akun runtime aplikasi.
-- 5) Terapkan HTTPS, validasi upload, penyimpanan file di luar public,
--    backup database + file, dan uji pemulihan backup.
