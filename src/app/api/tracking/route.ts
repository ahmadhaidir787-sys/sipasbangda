import { NextRequest, NextResponse } from "next/server";
import { prisma } from "@/lib/prisma";
import { isOperatorUnit, requireApiSession } from "@/lib/rbac";

export async function GET(req: NextRequest) {
  const auth = await requireApiSession();
  if ("error" in auth) return auth.error;

  const q = req.nextUrl.searchParams.get("q")?.trim() ?? "";
  if (!q) {
    return NextResponse.json({ suratMasuk: [], suratKeluar: [] });
  }

  const operatorOnly = isOperatorUnit(auth.user);

  const [sm, sk] = await Promise.all([
    operatorOnly
      ? Promise.resolve([])
      : prisma.surat_masuk.findMany({
          where: {
            OR: [
              { nomor_agenda: { contains: q } },
              { nomor_agenda_sesditjen: { contains: q } },
              { nomor_surat: { contains: q } },
              { perihal: { contains: q } },
              { asal_nama: { contains: q } },
            ],
          },
          orderBy: { id: "desc" },
          take: 25,
        }),
    prisma.surat_keluar.findMany({
      where: {
        AND: [
          operatorOnly ? { unit_pengolah_id: BigInt(auth.user.unitId) } : {},
          {
            OR: [
              { nomor_agenda: { contains: q } },
              { nomor_surat: { contains: q } },
              { nomor_disposisi: { contains: q } },
              { perihal: { contains: q } },
              { tujuan_nama: { contains: q } },
            ],
          },
        ],
      },
      orderBy: { id: "desc" },
      take: 25,
    }),
  ]);

  return NextResponse.json({
    suratMasuk: sm.map((s) => ({
      id: Number(s.id),
      nomorAgenda: s.nomor_agenda,
      nomorSurat: s.nomor_surat,
      asalNama: s.asal_nama,
      perihal: s.perihal,
      status: s.status,
      tanggalTerima: s.tanggal_terima.toISOString().slice(0, 10),
    })),
    suratKeluar: sk.map((s) => ({
      id: Number(s.id),
      nomorAgenda: s.nomor_agenda,
      nomorSurat: s.nomor_surat,
      nomorDisposisi: s.nomor_disposisi,
      tujuanNama: s.tujuan_nama,
      perihal: s.perihal,
      status: s.status,
    })),
  });
}
