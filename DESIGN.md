# DESIGN.md — SIPAS-BANGDA

Pedoman desain antarmuka untuk **SIPAS-BANGDA** (Sistem Informasi Pengelolaan Administrasi Surat — Ditjen Bina Pembangunan Daerah, Kemendagri).

## Prinsip Desain

- **Formal & Pemerintahan**: bersih, kontras tinggi, hierarki informasi jelas untuk operator administrasi dan pimpinan.
- **Anti-AI-Slop**: hindari gradien dekoratif berlebihan, kartu bersarang tanpa tujuan, atau animasi yang menghambat alur kerja input surat.
- **Print-First untuk Disposisi**: halaman cetak (`src/app/cetak-disposisi/`) harus rapi di kertas putih dengan menyembunyikan elemen `.no-print`.

## Palet Warna (Tailwind v4)

- **Latar Utama**: `bg-slate-50` (`#f8fafc`)
- **Teks Utama**: `text-slate-900` (`#0f172a`)
- **Sidebar Navigasi**: `bg-slate-900` (`#0f172a`) dengan teks `text-slate-100` dan subjudul `text-slate-400`
- **Permukaan Kartu / Panel**: `bg-white` dengan batas halus (`border-slate-200`)
- **Status Semantik**: hijau untuk selesai/terverifikasi, kuning/amber untuk menunggu disposisi/tindak lanjut, merah untuk prioritas tinggi/error.

## Tata Letak & Komponen

- **AppShell** (`src/components/AppShell.tsx`): sidebar tetap `w-64` pada desktop (`lg:static`), drawer responsif pada mobile, menampilkan logo `/assets/logo_kemendagri.png` dan menu berbasis peran (`NAV_ITEMS`).
- **Aksesibilitas**: gunakan label eksplisit pada form persuratan, kontras teks memadai, dan ikon `lucide-react` berukuran konsisten.
