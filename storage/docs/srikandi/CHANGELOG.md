# Changelog — Submodul Mandiri Backup SRIKANDI

## [1.3.0] - 2026-12-28

### Added (Roadmap Fase 3)
- **Ekspor CSV Rekap Progres** (`src/lib/srikandi/export.ts`, `src/app/api/srikandi/export/route.ts`):
  - Endpoint `GET /api/srikandi/export` (RBAC + isolasi `owner_user_id`, mendukung filter `q`, `moduleSource`, `status`, `profileId`, serta tercatat di `audit_logs`).
  - Proteksi CSV Formula Injection (`=`, `+`, `-`, `@`, `\t`, `\r`) dan UTF-8 BOM agar terbaca rapi di Microsoft Excel.
- **Analitik Progres Ringkas** (`src/app/api/srikandi/documents/route.ts`, `src/app/srikandi/SrikandiClient.tsx`):
  - Menambahkan rekap jumlah dokumen, jumlah terindeks teks PDF, dan distribusi `status_srikandi` pada halaman `/srikandi` beserta tombol **Ekspor CSV**.
- **Pengujian** (`tests/srikandi.test.ts`):
  - Menambahkan 2 unit test untuk proteksi CSV formula injection, escaping RFC 4180, dan pembentukan CSV ber-BOM.

## [1.2.0] - 2026-12-28

### Added (Roadmap Fase 2)
- **Antrean & Concurrency Lock** (`src/lib/srikandi/queue.ts`, `src/lib/srikandi/scraper.ts`):
  - Lock per-profil (`tryAcquireProfileLock`/`releaseProfileLock`) untuk mencegah sinkronisasi ganda pada profil yang sama.
  - Semaphore slot Chromium (`runWithChromiumSlot`, default maks 2 proses paralel via `SRIKANDI_MAX_CONCURRENT_BROWSERS`).
- **Ekstraksi Teks PDF & Full-Text Search** (`src/lib/srikandi/pdf-extract.ts`, `src/app/api/srikandi/documents/route.ts`, `src/app/srikandi/SrikandiClient.tsx`):
  - Ekstraksi teks UTF-8 dari berkas PDF valid menggunakan `pdftotext` (Poppler) ke `srikandi_documents.raw_text`.
  - Pencarian `/api/srikandi/documents?q=...` kini menembus isi `raw_text` serta menampilkan badge `Teks PDF` di UI.
- **Sinkronisasi Terjadwal & Notifikasi Sesi** (`scripts/srikandi-cron-sync.ts`, `src/lib/srikandi/scraper.ts`):
  - Script cron `scripts/srikandi-cron-sync.ts` untuk sinkronisasi otomatis profil berstatus `VALID`.
  - Notifikasi otomatis (terdeduplikasi 24 jam) ke tabel `notifications` saat sesi kedaluwarsa atau terkunci di `/profile`.
- **Pengujian** (`tests/srikandi.test.ts`):
  - Menambahkan 3 unit test untuk lock profil, semaphore Chromium, dan fallback aman ekstraksi PDF.

## [1.1.0] - 2026-12-28

### Added (Roadmap Fase 1)
- **Intersepsi API SPA & Deep Scrape Detail** (`src/lib/srikandi/scraper.ts`, `src/lib/srikandi/storage.ts`):
  - Listener response JSON untuk daftar & halaman detail SRIKANDI serta ekstraksi URL S3 (`extractS3UrlsFromApiPayloads`).
  - Ekspansi accordion halaman detail (*Daftar Verifikator*, *Daftar Penandatangan*, *Linimasa*, *Daftar Riwayat*, *Lampiran*) dan penyimpanan `isi_ringkas`, `verifikator_json`, `penandatangan_json`, `linimasa_json`, serta `detail_metadata`.
- **Opsi & Tampilan Detail Progres** (`src/app/srikandi/SrikandiClient.tsx`, `src/app/api/srikandi/sync/route.ts`, `scripts/srikandi-scrape.ts`):
  - Checkbox `Ambil Detail Progres (Verifikator & Linimasa)` (default aktif) dan flag CLI `--no-details`.
  - Modal **Detail Progres** kini merender tabel **Daftar Verifikator**, **Daftar Penandatangan**, dan **Linimasa / Riwayat Progres**.
- **Pengujian** (`tests/srikandi.test.ts`):
  - Menambahkan unit test untuk `extractS3UrlsFromApiPayloads` dan `pickIsiRingkas`.

## [1.0.0] - 2026-12-28

### Added
- **Skema Database Mandiri** (`prisma/schema.prisma`):
  - `srikandi_profiles`: manajemen profil SRIKANDI per `owner_user_id` dengan status sesi (`UNKNOWN`, `VALID`, `EXPIRED`).
  - `srikandi_sync_runs`: pencatatan riwayat sinkronisasi (`RUNNING`, `SUCCESS`, `FAILED`, statistik `total_fetched`, `new_items`, `updated_items`).
  - `srikandi_documents`: penyimpanan backup naskah SRIKANDI per-user dengan kunci deduplikasi `external_key` (SHA-256).
  - `srikandi_attachments`: penyimpanan metadata lampiran PDF dengan verifikasi header `%PDF-` dan hash `sha256`.
- **Core Library & CLI** (`src/lib/srikandi/`, `scripts/srikandi-scrape.ts`):
  - Enkripsi `storageState` browser menggunakan `AES-256-GCM` (`src/lib/srikandi/crypto.ts`).
  - Isolasi direktori sesi dan lampiran per-user di `storage/srikandi/` (`src/lib/srikandi/storage.ts`).
  - Crawler Playwright Node.js/TypeScript mandiri untuk modul `verifikasi_naskah`, `surat_masuk`, `surat_keluar`, dan `disposisi` (`src/lib/srikandi/scraper.ts`).
  - Session manager login & OTP interaktif via UI (`src/lib/srikandi/login-session.ts`) dengan TTL 5 menit.
- **API Routes RBAC** (`src/app/api/srikandi/*`):
  - `GET/POST /api/srikandi/profiles` (termasuk `adminOverview` metadata-only untuk `SUPER_ADMIN`).
  - `GET /api/srikandi/documents` & `GET /api/srikandi/documents/[id]` (pencarian cepat & detail progres, terkunci ke `owner_user_id`).
  - `GET /api/srikandi/attachments/[id]` (unduhan aman dengan proteksi path traversal).
  - `GET/POST /api/srikandi/sync` (riwayat sync & pemicu sinkronisasi).
  - `POST /api/srikandi/auth` (alur login `init` → `credentials` + CAPTCHA visual → `otp` → `cancel`).
- **Antarmuka Pengguna** (`src/app/srikandi/`):
  - Halaman `/srikandi` di `AppShell.tsx` dengan pencarian cepat, modal detail progres, riwayat sync, tab Monitor User (`SUPER_ADMIN`), dan modal Login/OTP.
- **Pengujian** (`tests/srikandi.test.ts`):
  - 7 unit test mencakup enkripsi/dekripsi sesi, isolasi lintas-user, proteksi path traversal, validasi `%PDF-`, deduplikasi `external_key`, dan filter artefak UI.

### Fixed
- Mengatasi false-positive deteksi sesi `EXPIRED` saat portal SRIKANDI mengarahkan ke `/profile` (yang memiliki input `type="password"` untuk ganti kata sandi).
- Menambahkan viewport `1440x900` serta navigasi klik sidebar MUI (`/beranda` → menu modul) agar context React SPA SRIKANDI tetap terjaga.
- Menambahkan deteksi kunci kebijakan ganti kata sandi 3 bulanan pada `/profile` agar sistem melaporkan pesan error yang jelas alih-alih `SUCCESS` 0 data.
