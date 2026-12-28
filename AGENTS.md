# AGENTS.md — SIPAS-BANGDA

Panduan ringkas bagi agent yang bekerja di repositori `/home/aseps/projects/sipasbangda`.
Aturan global tetap mengikuti `~/.gemini/GEMINI.md` (bahasa Indonesia, storage isolation, higiene secret).

## Ringkasan Stack

- **Framework**: Next.js 15 (App Router), React 19, TypeScript 5.9
- **Database & ORM**: MySQL dengan Prisma 6 (`prisma/schema.prisma`)
- **Styling & Ikon**: Tailwind CSS v4 (`@tailwindcss/postcss`), `lucide-react`
- **Validasi & Keamanan**: `zod`, `bcryptjs` (kompatibel hash PHP `$2y$` & Node `$2b$`)
- **Testing**: Vitest 4 (`tests/*.test.ts`)

## Perintah Verifikasi Wajib

Sebelum menyatakan perubahan selesai, jalankan:

```bash
npm run typecheck
npm test
npm run build
```

Untuk audit ganda kode & UI (dijalankan dari `/home/aseps/MCP`):

```bash
/home/aseps/MCP/.venv/bin/python /home/aseps/MCP/scripts/ops/run_project_dual_audit.py /home/aseps/projects/sipasbangda
```

## Konvensi Proyek

- **Bahasa**: UI, pesan validasi, komentar kode, dan pesan commit dalam **Bahasa Indonesia**.
- **Storage Isolation**: berkas unggahan dan arsip PDF disimpan di `storage/`, bukan di `src/` atau `public/`.
- **Keamanan**: seluruh rute API terproteksi RBAC (`src/lib/rbac.ts`), unduhan berkas melalui `src/lib/files.ts`, dan aktivitas tercatat di `src/lib/audit.ts`.
- **Cetak Disposisi**: elemen navigasi/tombol aksi non-cetak wajib memakai class `.no-print` (lihat `src/app/globals.css`).
