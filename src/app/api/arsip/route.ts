import { NextResponse } from "next/server";
import { prisma } from "@/lib/prisma";
import { isOperatorUnit, requireApiSession } from "@/lib/rbac";

export async function GET() {
  const auth = await requireApiSession([
    "SUPER_ADMIN",
    "ADMIN_PERSURATAN",
    "VERIFIKATOR",
    "OPERATOR_UNIT",
  ]);
  if ("error" in auth) return auth.error;

  const opOnly = isOperatorUnit(auth.user);

  const [smFiles, skFiles, smList, skList] = await Promise.all([
    opOnly
      ? Promise.resolve([])
      : prisma.surat_masuk_files.findMany({
          orderBy: { id: "desc" },
          take: 50,
          include: {
            surat_masuk: { select: { nomor_agenda: true, perihal: true } },
          },
        }),
    prisma.surat_keluar_files.findMany({
      where: opOnly
        ? { surat_keluar: { unit_pengolah_id: BigInt(auth.user.unitId) } }
        : undefined,
      orderBy: { id: "desc" },
      take: 50,
      include: {
        surat_keluar: { select: { nomor_agenda: true, perihal: true } },
      },
    }),
    opOnly
      ? Promise.resolve([])
      : prisma.surat_masuk.findMany({
          orderBy: { id: "desc" },
          take: 50,
          select: { id: true, nomor_agenda: true, perihal: true },
        }),
    prisma.surat_keluar.findMany({
      where: opOnly ? { unit_pengolah_id: BigInt(auth.user.unitId) } : undefined,
      orderBy: { id: "desc" },
      take: 50,
      select: { id: true, nomor_agenda: true, perihal: true },
    }),
  ]);

  return NextResponse.json({
    files: [
      ...smFiles.map((f) => ({
        id: Number(f.id),
        type: "SURAT_MASUK",
        nomorAgenda: f.surat_masuk.nomor_agenda,
        perihal: f.surat_masuk.perihal,
        originalName: f.original_name,
        sizeBytes: Number(f.size_bytes),
        versionNo: f.version_no,
        kategoriFile: f.kategori_file,
      })),
      ...skFiles.map((f) => ({
        id: Number(f.id),
        type: "SURAT_KELUAR",
        nomorAgenda: f.surat_keluar.nomor_agenda,
        perihal: f.surat_keluar.perihal,
        originalName: f.original_name,
        sizeBytes: Number(f.size_bytes),
        versionNo: f.version_no,
        kategoriFile: f.kategori_file,
      })),
    ],
    suratMasuk: smList.map((s) => ({
      id: Number(s.id),
      nomorAgenda: s.nomor_agenda,
      perihal: s.perihal,
    })),
    suratKeluar: skList.map((s) => ({
      id: Number(s.id),
      nomorAgenda: s.nomor_agenda,
      perihal: s.perihal,
    })),
  });
}
