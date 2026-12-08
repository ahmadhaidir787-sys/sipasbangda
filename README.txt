SIPAS-BANGDA - LOGIN PHP & MYSQL LOKAL
======================================

Kebutuhan:
- XAMPP dengan PHP 8.1+ dan MySQL/MariaDB aktif
- Ekstensi PDO MySQL aktif
- Browser modern

INSTALASI LOKAL (XAMPP)
1. Ekstrak folder SIPAS_BANGDA_Login_Local ke C:\xampp\htdocs\
2. Pastikan nama folder menjadi C:\xampp\htdocs\sipasbangda
   (boleh rename folder SIPAS_BANGDA_Login_Local menjadi sipasbangda).
3. Buka XAMPP Control Panel, jalankan Apache dan MySQL.
4. Buka http://localhost/phpmyadmin
5. Pilih Import, lalu impor file database.sql.
   File ini membuat database db_administrasi_surat beserta tabel inti.
6. Buka config/database.php. Default XAMPP: host 127.0.0.1, database
   db_administrasi_surat, username root, password kosong. Ubah jika berbeda.
7. Buka http://localhost/sipasbangda/setup_admin.php
8. Buat akun Super Admin. Password minimal 12 karakter.
9. Setelah berhasil, HAPUS setup_admin.php dari folder aplikasi.
10. Buka http://localhost/sipasbangda/login.php dan masuk.

FITUR PAKET
- Login menggunakan username atau email.
- Password disimpan menggunakan password_hash() dan diperiksa dengan password_verify().
- PDO prepared statements.
- CSRF token pada form.
- Session ID diperbarui setelah login.
- Pembatasan percobaan login sederhana berbasis sesi.
- Akun nonaktif tidak dapat login.
- Dashboard membaca angka dari database.
- Super Admin dapat menambah pengguna dan mengaktifkan/nonaktifkan akun.

PENTING
- Paket ini adalah tahap awal autentikasi dan dashboard, bukan aplikasi persuratan lengkap.
- Menu surat masuk/keluar/disposisi masih placeholder dan akan dibuat pada tahap berikutnya.
- Jangan gunakan data surat dinas asli sebelum aplikasi melewati uji keamanan, backup,
  pengaturan hak akses, dan persetujuan pengelola TIK instansi.
- Jangan mengunggah config/database.php atau database.sql ke hosting publik.
- Untuk penggunaan selain localhost, aktifkan HTTPS, gunakan user database khusus
  dengan hak minimum, ganti konfigurasi default, dan lindungi file konfigurasi.
