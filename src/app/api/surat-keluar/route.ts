import { NextRequest, NextResponse } from "next/server";
import { z } from "zod";
import { prisma } from "@/lib/prisma";
import { isOperatorUnit, requireApiSession } from "@/lib/rbac";
import { auditLog } from "@/lib/audit";
import { getClientIp, getUserAgent, verifySameOrigin } from "@/lib/http";
import {
  nextDisposisiInternalSequence,
  nextSuratKeluarSequence,
} from "@/lib/numbering";

const createSuratKeluarSchema = z.object({
  nomorSurat: z.string().trim().max(180).nullable().optional(),
  tanggalSurat: z.string().regex(/^\d{4}-\d{2}-\d{2}$/).nullable().optional(),
  unitPengolahId: z.number().int().positive().optional(),
  tujuanNama: z.string().trim().min(1, "Tujuan surat wajib diisi.").max(200),
  tujuanUnitId: z.number().int().positive().nullable().optional(),
  tujuanAlamat: z.string().trim().max(1000).nullable().optional(),
  perihal: z.string().trim().min(1, "Perihal wajib diisi.").max(500),
  nomorNotaDinas: z.string().trim().max(180).nullable().optional(),
  tanggalNotaDinas: z.string().regex(/^\d{4}-\d{2}-\d{2}$/).nullable().optional(),
  keterangan: z.string().trim().max(5000).nullable().optional(),
  sifatSurat: z.enum(["BIASA", "PENTING", "SEGERA", "RAHASIA", "SANGAT_RAHASIA"]).default("BIASA"),
  status: z
    .enum([
      "KONSEP",
      "DIPERIKSA",
      "MENUNGGU_PERSETUJUAN",
      "DISETUJUI",
      "SUDAH_DINOMORI",
      "DIKIRIM",
      "DIARSIPKAN",
      "DIBATALKAN",
      "DITANDATANGANI",
      "DISPOSISI",
      "SELESAI",
    ])
    .default("KONSEP"),
});

export async function GET(req: NextRequest) {
  const auth = await requireApiSession([
    "SUPER_ADMIN",
    "ADMIN_PERSURATAN",
    "VERIFIKATOR",
    "KOORDINATOR_VIEWER",
    "OPERATOR_UNIT",
  ]);
  if ("error" in auth) return auth.error;

  const q = req.nextUrl.searchParams.get("q")?.trim() ?? "";
  const status = req.nextUrl.searchParams.get("status")?.trim() ?? "";
  const unitFilter = isOperatorUnit(auth.user)
    ? { unit_pengolah_id: BigInt(auth.user.unitId) }
    : {};

  const items = await prisma.surat_keluar.findMany({
    where: {
      AND: [
        unitFilter,
        status ? { status } : {},
        q
          ? {
              OR: [
                { nomor_agenda: { contains: q } },
                { nomor_surat: { contains: q } },
                { nomor_disposisi: { contains: q } },
                { perihal: { contains: q } },
                { tujuan_nama: { contains: q } },
              ],
            }
          : {},
      ],
    },
    include: {
      units_surat_keluar_unit_pengolah_idTounits: {
        select: { unit_code: true, unit_name: true },
      },
    },
    orderBy: { id: "desc" },
    take: 100,
  });

  return NextResponse.json({
    items: items.map((s) => ({
      id: Number(s.id),
      nomorAgenda: s.nomor_agenda,
      nomorSurat: s.nomor_surat,
      nomorNotaDinas: s.nomor_nota_dinas,
      nomorDisposisi: s.nomor_disposisi,
      tanggalSurat: s.tanggal_surat ? s.tanggal_surat.toISOString().slice(0, 10) : null,
      unitPengolahId: Number(s.unit_pengolah_id),
      unitPengolahName: s.units_surat_keluar_unit_pengolah_idTounits.unit_name,
      tujuanNama: s.tujuan_nama,
      perihal: s.perihal,
      sifatSurat: s.sifat_surat,
      status: s.status,
    })),
  });
}

export async function POST(req: NextRequest) {
  if (!verifySameOrigin(req)) {
    return NextResponse.json({ error: "Origin tidak diizinkan." }, { status: 403 });
  }
  const auth = await requireApiSession([
    "SUPER_ADMIN",
    "ADMIN_PERSURATAN",
    "OPERATOR_UNIT",
  ]);
  if ("error" in auth) return auth.error;

  let body: unknown;
  try {
    body = await req.json();
  } catch {
    return NextResponse.json({ error: "Payload JSON tidak valid." }, { status: 400 });
  }

  const parsed = createSuratKeluarSchema.safeParse(body);
  if (!parsed.success) {
    return NextResponse.json(
      { error: parsed.error.issues[0]?.message ?? "Data surat keluar tidak valid." },
      { status: 400 }
    );
  }

  const data = parsed.data;
  const effectiveUnitId = isOperatorUnit(auth.user)
    ? auth.user.unitId
    : data.unitPengolahId ?? auth.user.unitId;

  const unit = await prisma.units.findUnique({ where: { id: BigInt(effectiveUnitId) } });
  if (!unit) {
    return NextResponse.json({ error: "Unit pengolah tidak ditemukan." }, { status: 400 });
  }

  const tahun = data.tanggalSurat
    ? Number(data.tanggalSurat.slice(0, 4))
    : new Date().getFullYear();

  const created = await prisma.$transaction(async (tx) => {
    const seq = await nextSuratKeluarSequence(tx, unit.unit_code, tahun);
    const nomorDisposisi =
      data.status === "DISPOSISI"
        ? await nextDisposisiInternalSequence(tx, unit.unit_code, tahun)
        : null;

    const row = await tx.surat_keluar.create({
      data: {
        nomor_agenda: seq.nomorAgenda,
        tahun_agenda: tahun,
        urutan_agenda: seq.urutan,
        nomor_surat: data.nomorSurat ?? null,
        tanggal_surat: data.tanggalSurat ? new Date(`${data.tanggalSurat}T00:00:00Z`) : null,
        unit_pengolah_id: unit.id,
        tujuan_nama: data.tujuanNama,
        tujuan_unit_id: data.tujuanUnitId != null ? BigInt(data.tujuanUnitId) : null,
        tujuan_alamat: data.tujuanAlamat ?? null,
        perihal: data.perihal,
        nomor_nota_dinas: data.nomorNotaDinas ?? null,
        nomor_disposisi: nomorDisposisi,
        tanggal_nota_dinas: data.tanggalNotaDinas
          ? new Date(`${data.tanggalNotaDinas}T00:00:00Z`)
          : null,
        keterangan: data.keterangan ?? null,
        sifat_surat: data.sifatSurat,
        status: data.status,
        created_by: BigInt(auth.user.id),
      },
    });

    await tx.surat_keluar_status_histories.create({
      data: {
        surat_keluar_id: row.id,
        status_lama: null,
        status_baru: data.status,
        keterangan: "Registrasi surat keluar / internal",
        changed_by: BigInt(auth.user.id),
      },
    });

    if (data.keterangan && data.keterangan.trim() !== "") {
      await tx.surat_keluar_keterangan_histories.create({
        data: {
          surat_keluar_id: row.id,
          keterangan: data.keterangan.trim(),
          created_by: BigInt(auth.user.id),
        },
      });
    }

    return row;
  });

  await auditLog({
    userId: auth.user.id,
    action: "CREATE_SURAT_KELUAR",
    entityType: "surat_keluar",
    entityId: created.id,
    newValues: { nomorAgenda: created.nomor_agenda, nomorDisposisi: created.nomor_disposisi },
    ipAddress: getClientIp(req),
    userAgent: getUserAgent(req),
  });

  return NextResponse.json(
    {
      id: Number(created.id),
      nomorAgenda: created.nomor_agenda,
      nomorDisposisi: created.nomor_disposisi,
    },
    { status: 201 }
  );
}
