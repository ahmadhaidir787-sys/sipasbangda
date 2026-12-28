# Ekosistem Dokumentasi Submodul SRIKANDI

Direktori ini menyimpan riwayat pengembangan, catatan audit, pemetaan tantangan, dan rencana pengembangan lanjutan untuk submodul mandiri **Backup & Progres SRIKANDI** pada `sipasbangda/` (terisolasi dari kode sumber di `src/`).

## Struktur Dokumen

| Dokumen | Fungsi |
| :--- | :--- |
| [CHANGELOG.md](./CHANGELOG.md) | Riwayat perubahan kronologis (fitur, perbaikan bug, perubahan skema) |
| [AUDIT_AND_ROADMAP.md](./AUDIT_AND_ROADMAP.md) | Hasil audit teknis & keamanan, potensi tantangan, dan roadmap pengembangan |

## Konvensi Pencatatan

1. Setiap penambahan fitur, perubahan skema Prisma, atau perbaikan bug pada submodul SRIKANDI dicatat pada [CHANGELOG.md](./CHANGELOG.md) dengan format tanggal (`YYYY-MM-DD`) dan kategori (`Added`, `Changed`, `Fixed`, `Security`).
2. Jangan pernah mencatat kredensial, password, kode OTP, atau isi token sesi ke dalam file dokumentasi mana pun.
3. Direktori `storage/docs/` tidak boleh diakses publik melalui HTTP (`storage/.htaccess` memblokir akses langsung).
