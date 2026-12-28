# Audit Teknis, Pemetaan Tantangan & Roadmap Pengembangan

Tanggal Audit: `2026-12-28`

## 1. Ringkasan Hasil Audit Saat Ini

| Aspek | Status | Catatan Teknis |
| :--- | :--- | :--- |
| **Isolasi Multi-User** | Baik | Seluruh query `srikandi_documents`, `srikandi_attachments`, `srikandi_profiles`, dan `srikandi_sync_runs` dikunci ke `owner_user_id = user.id`. `SUPER_ADMIN` hanya melihat metadata profil & status sync. |
| **Keamanan Sesi & File** | Baik | `storageState` dienkripsi `AES-256-GCM` (`v1:iv:tag:cipher`), kata sandi & OTP tidak pernah disimpan di DB/log, path lampiran divalidasi dengan `resolveSafeSrikandiFilePath`, akses HTTP ke `storage/` diblokir `.htaccess`. |
| **Kualitas & Uji** | Lulus | `npm run typecheck` (0 error), `npm test` (4 file, 14 test lulus), `next.config.mjs` mengecualikan `playwright` dari bundle client/server via `serverExternalPackages`. |

---

## 2. Pemetaan Potensi Tantangan

### A. Tantangan Teknis & Browser Automation
1. **Sesi Login In-Memory (`pendingLogins`)**:
   - `login-session.ts` menyimpan objek Playwright `Browser`/`Page` di memori proses Node.js. Jika `sipasbangda` dijalankan dalam mode multi-worker/cluster (PM2 cluster atau serverless), request `init`, `credentials`, dan `otp` bisa jatuh ke worker berbeda.
   - *Mitigasi*: Jalankan `sipasbangda` sebagai single-instance Node (`next start`) atau pindahkan worker Playwright ke daemon terpisah (Redis/queue) bila kelak skala membesar.
2. **Ketergantungan pada DOM Portal SRIKANDI**:
   - Perubahan struktur UI Material-UI pada `srikandi.arsip.go.id` (misalnya label menu sidebar atau urutan kolom tabel) dapat memengaruhi ekstraksi.
   - *Mitigasi*: Pertahankan pendekatan *header-aware mapping* dan pertimbangkan intersepsi response XHR/Fetch API internal SRIKANDI sebagai sumber data primer yang lebih stabil daripada DOM scraping.
3. **Beban Memori Chromium Headless**:
   - Jika beberapa user menekan **Sinkronkan** secara bersamaan, beberapa instance Chromium akan berjalan paralel di server.
   - *Mitigasi*: Tambahkan *concurrency lock / queue* (misalnya maksimal 1–2 browser aktif bersamaan) dan batas halaman (`maxPages`).

### B. Tantangan Operasional & Kebijakan Portal
1. **Kebijakan Portal SRIKANDI (Contoh: Ganti Password 3 Bulanan & CAPTCHA/OTP)**:
   - Portal SRIKANDI dapat memblokir akses ke modul jika akun wajib mengganti kata sandi di `/profile`, atau sesi dapat kedaluwarsa sewaktu-waktu.
2. **Ekstraksi Detail & Lampiran (`raw_text`, `verifikator_json`, `linimasa_json`)**:
   - Saat ini sinkronisasi utama mengambil daftar tabel dan mengunduh PDF lampiran bila dicentang. Halaman detail (linimasa verifikator & penandatangan) belum diekstrak secara mendalam pada worker Node.js untuk menjaga kecepatan.
3. **Kebersihan Lampiran HTML Error**:
   - Portal terkadang mengembalikan halaman HTML error saat sesi habis di tengah unduhan. Validasi `%PDF-` sudah menandai `is_valid_pdf = false`, namun perlu mekanisme *retry* atau pembersihan file non-PDF berkala.

---

## 3. Roadmap Pengembangan Lanjutan

### Fase 1 — Pengayaan Data Progres (Prioritas Tinggi — ✅ SELESAI v1.1.0)
- **Ekstraksi Halaman Detail (Deep Scrape)**: Mengambil `verifikator_json`, `penandatangan_json`, `linimasa_json`, dan `isi_ringkas` dari halaman detail naskah agar modal **Detail Progres** menampilkan alur posisi surat secara lengkap. *(Terimplementasi)*
- **Intersepsi API SPA**: Menangkap payload JSON langsung dari response jaringan SRIKANDI saat halaman tabel/detail dimuat beserta ekstraksi URL S3. *(Terimplementasi)*

### Fase 2 — Keandalan Multi-User & Otomasi (✅ SELESAI v1.2.0)
- **Antrean Job & Rate Limiting**: Membatasi jumlah proses Chromium paralel per server (`SRIKANDI_MAX_CONCURRENT_BROWSERS`) dan mencegah double-click sync pada profil yang sama. *(Terimplementasi)*
- **Ekstraksi Teks PDF (Full-Text Search)**: Mengekstrak teks dari file PDF valid (`is_valid_pdf = true`) ke `raw_text` menggunakan `pdftotext` sehingga pencarian di `/srikandi` menembus isi dokumen. *(Terimplementasi)*
- **Sinkronisasi Terjadwal Opsional**: Cron per-user (`scripts/srikandi-cron-sync.ts`) untuk profil yang memiliki sesi `VALID`, dengan notifikasi otomatis ke tabel `notifications` jika sesi berubah menjadi `EXPIRED`. *(Terimplementasi)*

### Fase 3 — Analitik & Ekspor (✅ SELESAI v1.3.0)
- **Ekspor CSV & Rekap Progres**: Mengunduh rekap status naskah SRIKANDI milik user melalui `/api/srikandi/export` (UTF-8 BOM, proteksi CSV formula injection) dan ringkasan analitik status di `/srikandi`. *(Terimplementasi)*
- **Integrasi Opsional ke `sipasbangda`**: Jika di masa depan dibutuhkan, tombol opsional untuk menyalin metadata terpilih tanpa mengubah sifat mandiri brankas backup. *(Ditangguhkan — menunggu kebutuhan)*
