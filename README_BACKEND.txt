SIPAS-BANGDA - BACKEND PHP NATIVE + MYSQL (PENGEMBANGAN LOKAL)

Paket ini melanjutkan paket login lokal sebelumnya. Fitur aktif: login, dashboard DB, pengguna (paket awal), registrasi surat masuk, surat keluar, pencatatan disposisi multi-unit, monitoring perkembangan, master unit (Super Admin), dan audit log.

INSTALASI XAMPP
1. Ekstrak folder SIPAS_BANGDA_Login_Local ke C:\xampp\htdocs\sipasbangda (isi folder langsung di sini; pastikan index.php ada di root).
2. Jalankan Apache dan MySQL dari XAMPP.
3. Buka http://localhost/phpmyadmin. Buat database db_administrasi_surat (utf8mb4_unicode_ci).
4. Pilih database tersebut > Import > pilih database.sql dari paket awal. Jika database sudah pernah dibuat, jangan impor ulang ke database berisi data produksi; gunakan database pengembangan kosong atau backup dahulu.
5. Periksa config/database.php: host 127.0.0.1, database db_administrasi_surat, username root, password sesuai MySQL lokal.
6. Buka http://localhost/sipasbangda/setup_admin.php untuk membuat Super Admin pertama. Setelah berhasil, HAPUS atau ganti nama setup_admin.php.
7. Buka http://localhost/sipasbangda/login.php dan login dengan akun yang baru dibuat.

MENU
Dashboard, Surat Masuk, Surat Keluar, Disposisi, Monitoring, Master Unit, Pengaturan Pengguna, Log Aktivitas. Master Unit dan Log Aktivitas dibatasi Super Admin. Modul transaksi membatasi input berdasarkan peran yang ditetapkan.

PENTING
- Ini versi backend awal untuk pengujian lokal, belum merupakan sistem produksi yang telah diaudit keamanan. Gunakan data simulasi dahulu.
- Unit Eselon I/II adalah master data dan objek monitoring, bukan akun login. Perkembangan diinput petugas ULA berdasarkan konfirmasi/bukti.
- Nomor agenda dihasilkan dalam transaksi dan dikunci per jenis/tahun. Format contoh SM/ULA/0001/XI/2026 dan SK/ULA/0001/XI/2026; pastikan format resmi internal disetujui sebelum digunakan.
- Upload dokumen, versi file, ekspor laporan, dan workflow verifikasi formal belum diaktifkan dalam paket ini.
- Atur timezone PHP/server ke Asia/Jakarta. Jangan gunakan dokumen dinas asli sebelum hosting dan keamanan disetujui instansi.
- Untuk hosting publik: HTTPS wajib, direktori config/includes/storage harus di luar webroot atau diblokir, database dengan user berhak minimum, backup terenkripsi, validasi upload/malware, dan uji pemulihan.

MODUL LANJUTAN: ARSIP DIGITAL
1. Pastikan database yang dipakai sudah memiliki tabel surat_masuk_files, surat_keluar_files, dan monitoring_update_files (tersedia pada database.sql paket ini).
2. Pastikan folder storage/uploads dapat ditulis oleh proses Apache. Folder tersebut sudah memiliki .htaccess untuk menolak akses HTTP langsung.
3. Buka menu Arsip Digital. Petugas berwenang dapat mengunggah PDF untuk surat masuk, surat keluar, atau bukti tindak lanjut.
4. Batas ukuran aplikasi 10 MB per file. Jika batas PHP lebih kecil, sesuaikan upload_max_filesize=10M dan post_max_size=12M di php.ini lalu restart Apache.
5. File diberi nama acak, diperiksa MIME/header PDF, dicatat dengan SHA-256, dan disimpan dengan metadata serta nomor versi. Pengunduhan wajib melalui file_download.php setelah login.
6. Dokumen terkait surat bersifat RAHASIA/SANGAT_RAHASIA hanya dapat diunduh oleh SUPER_ADMIN atau VERIFIKATOR. Pastikan pemetaan peran sesuai keputusan internal.
7. Pengujian ini tetap menggunakan dokumen simulasi. Untuk produksi, pindahkan storage ke luar document root, aktifkan pemindaian malware, backup terenkripsi, dan lakukan uji pemulihan.

NOMOR AGENDA SESDITJEN (OTOMATIS)
- Nomor Agenda Dirjen = Nomor Agenda surat (ULA), format 0001/L/2026, dibuat saat registrasi. Lembar disposisi Dirjen (cetak_disposisi.php) memakai nomor ini.
- Nomor Agenda Sesditjen dibuat otomatis, tidak lagi diketik manual. Format 0001/SET/L/2026, urutan sendiri per tahun pada tabel pimpinan_agenda_sequences (kode SES), kembali ke 0001 setiap awal tahun, dan tidak memengaruhi urutan Nomor Agenda surat.
- Nomor Sesditjen dibuat saat surat diregistrasi/diedit bila Pimpinan Pemberi Arahan = Sesditjen, atau saat Lembar Disposisi dari Sesditjen disimpan. Satu surat memakai satu nomor Sesditjen; nomor yang sudah terbentuk tidak diubah.
- Fungsi: ensure_agenda_sesditjen() dan generate_agenda_sesditjen() di includes/bootstrap.php. Tabel baru dibuat otomatis oleh includes/migrations.php. Data lama yang diketik manual tetap dipertahankan.
- Cetak: cetak_disposisi.php (Dirjen), cetak_disposisi_sesditjen.php (Sesditjen), cetak_disposisi_tupim.php (Kasubbag TU Pimpinan).

NOMOR & LEMBAR DISPOSISI SURAT INTERNAL
- Saat status naskah surat internal = DISPOSISI (registrasi, edit, atau Riwayat Keterangan), sistem membuat No. Disposisi otomatis, format 0001/SET/<singkatan unit kerja>/2026 (mis. 0001/SET/SUPD1/2026). Urutan terpisah per unit kerja pengolah dan per tahun (tabel pimpinan_agenda_sequences, kode DSK_<singkatan>), disimpan di surat_keluar.nomor_disposisi. Nomor tidak berubah bila status berubah lagi.
- No. Disposisi dan tombol "Cetak Lembar Disposisi" tampil di daftar, detail, dan Riwayat Keterangan surat internal hanya selama status = DISPOSISI. Lembar dicetak lewat cetak_disposisi_internal.php (memakai format lembar Sekretaris Ditjen; baris No. Disposisi menggantikan No. Agenda; kolom Diteruskan kepada/Arahan/Catatan dikosongkan untuk diisi pimpinan).
- Surat internal yang sudah berstatus DISPOSISI sebelum fitur ini diberi nomor otomatis oleh migrasi (urut tanggal dibuat). Nomor format lama 0001/DISP/2026 otomatis diganti ke format baru.

FOTO GEDUNG PADA HALAMAN LOGIN
- Simpan foto gedung sebagai assets/gedung-bangda.jpg sudah disertakan; untuk ketajaman lebih baik, ganti dengan foto lebar minimal 1600 px dan di bawah 500 KB (nama file tetap sama). Bila file tidak ada, latar kembali ke gradasi biru.
- Kepekatan lapisan gelap di atas foto diatur di akhir assets/app.css (angka alpha pada .login-art). Posisi foto dapat diubah dengan mengganti "center/cover" menjadi, misalnya, "center top/cover".

DROPDOWN BISA DIKETIK
- Semua pilihan dropdown (<select>) otomatis menjadi kolom yang bisa diketik untuk mencari, lewat assets/searchable-select.js (dimuat oleh page_bottom.php dan index.php). Nilai, validasi required, dan onchange tetap memakai <select> asli.
- Untuk mematikannya pada dropdown tertentu, tambahkan atribut data-no-search pada <select> tersebut.
