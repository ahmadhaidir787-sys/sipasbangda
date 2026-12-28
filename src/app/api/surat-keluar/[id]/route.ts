import { NextRequest, NextResponse } from "next/server";
import { z } from "zod";
import { prisma } from "@/lib/prisma";
import { isOperatorUnit, requireApiSession } from "@/lib/rbac";
import { auditLog } from "@/lib/audit";
import { getClientIp, getUserAgent, verifySameOrigin } from "@/lib/http";
import { nextDisposisiInternalSequence } from "@/lib/numbering";

const patchSuratKeluarSchema = z.object({
  nomorSurat: z.string().trim().max(180).nullable().optional(),
  tujuanNama: z.string().trim().min(1).max(200).optional(),
  perihal: z.string().trim().min(1).max(500).optional(),
  nomorNotaDinas: z.string().trim().max(180).nullable().optional(),
  keterangan: z.string().trim().max(5000).nullable().optional(),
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
    .optional(),
  catatanAdmin: z.string().trim().max(2000).nullable().optional(),
});

export async function GET(
  _req: NextRequest,
  context: { params: Promise<{ id: string }> }
) {
  const auth = await requireApiSession([
    "SUPER_ADMIN",
    "ADMIN_PERSURATAN",
    "VERIFIKATOR",
    "KOORDINATOR_VIEWER",
    "OPERATOR_UNIT",
  ]);
  if ("error" in auth) return auth.error;

  const { id } = await context.params;
  const skId = Number(id);
  if (!Number.isInteger(skId) || skId < 1) {
    return NextResponse.json({ error: "ID surat keluar tidak valid." }, { status: 400 });
  }

  const row = await prisma.surat_keluar.findUnique({
    where: { id: BigInt(skId) },
    include: {
      units_surat_keluar_unit_pengolah_idTounits: true,
      surat_keluar_status_histories: { orderBy: { changed_at: "desc" } },
      surat_keluar_keterangan_histories: { orderBy: { created_at: "desc" } },
      surat_keluar_files: { orderBy: { created_at: "desc" } },
    },
  });

  if (!row) {
    return NextResponse.json({ error: "Surat keluar tidak ditemukan." }, { status: 404 });
  }

  if (isOperatorUnit(auth.user) && Number(row.unit_pengolah_id) !== auth.user.unitId) {
    return NextResponse.json({ error: "Akses dibatasi ke unit Anda." }, { status: 403 });
  }

  return NextResponse.json({
    item: {
      id: Number(row.id),
      nomorAgenda: row.nomor_agenda,
      nomorSurat: row.nomor_surat,
      nomorNotaDinas: row.nomor_nota_dinas,
      nomorDisposisi: row.nomor_disposisi,
      tanggalSurat: row.tanggal_surat ? row.tanggal_surat.toISOString().slice(0, 10) : null,
      unitPengolahId: Number(row.unit_pengolah_id),
      unitPengolahCode: row.units_surat_keluar_unit_pengolah_idTounits.unit_code,
      unitPengolahName: row.units_surat_keluar_unit_pengolah_idTounits.unit_name,
      tujuanNama: row.tujuan_nama,
      perihal: row.perihal,
      keterangan: row.keterangan,
      sifatSurat: row.sifat_surat,
      status: row.status,
      histories: row.surat_keluar_status_histories.map((h) => ({
        id: Number(h.id),
        statusLama: h.status_lama,
        statusBaru: h.status_baru,
        catatan: h.keterangan,
        createdAt: h.changed_at,
      })),
      keteranganHistories: row.surat_keluar_keterangan_histories.map((kh) => ({
        id: Number(kh.id),
        keterangan: kh.keterangan,
        createdAt: kh.created_at,
      })),
      files: row.surat_keluar_files.map((f) => ({
        id: Number(f.id),
        originalName: f.original_name,
        sizeBytes: Number(f.size_bytes),
        kategoriFile: f.kategori_file,
        createdAt: f.created_at,
      })),
    },
  });
}

export async function PATCH(
  req: NextRequest,
  context: { params: Promise<{ id: string }> }
) {
  if (!verifySameOrigin(req)) {
    return NextResponse.json({ error: "Origin tidak diizinkan." }, { status: 403 });
  }
  const auth = await requireApiSession([
    "SUPER_ADMIN",
    "ADMIN_PERSURATAN",
    "VERIFIKATOR",
    "OPERATOR_UNIT",
  ]);
  if ("error" in auth) return auth.error;

  const { id } = await context.params;
  const skId = Number(id);
  if (!Number.isInteger(skId) || skId < 1) {
    return NextResponse.json({ error: "ID tidak valid." }, { status: 400 });
  }

  let body: unknown;
  try {
    body = await req.json();
  } catch {
    return NextResponse.json({ error: "Payload JSON tidak valid." }, { status: 400 });
  }

  const parsed = patchSuratKeluarSchema.safeParse(body);
  if (!parsed.success) {
    return NextResponse.json({ error: "Data pembaruan tidak valid." }, { status: 400 });
  }

  const existing = await prisma.surat_keluar.findUnique({
    where: { id: BigInt(skId) },
    include: { units_surat_keluar_unit_pengolah_idTounits: true },
  });
  if (!existing) {
    return NextResponse.json({ error: "Surat keluar tidak ditemukan." }, { status: 404 });
  }
  if (isOperatorUnit(auth.user) && Number(existing.unit_pengolah_id) !== auth.user.unitId) {
    return NextResponse.json({ error: "Akses dibatasi ke unit Anda." }, { status: 403 });
  }

  const data = parsed.data;
  await prisma.$transaction(async (tx) => {
    let nomorDisposisi = existing.nomor_disposisi;
    if (data.status === "DISPOSISI" && (!nomorDisposisi || nomorDisposisi === "")) {
      nomorDisposisi = await nextDisposisiInternalSequence(
        tx,
        existing.units_surat_keluar_unit_pengolah_idTounits.unit_code,
        existing.tahun_agenda
      );
    }

    await tx.surat_keluar.update({
      where: { id: existing.id },
      data: {
        nomor_surat: data.nomorSurat,
        tujuan_nama: data.tujuanNama,
        perihal: data.perihal,
        nomor_nota_dinas: data.nomorNotaDinas,
        nomor_disposisi: nomorDisposisi,
        keterangan: data.keterangan,
        status: data.status,
        catatan_admin: data.catatanAdmin,
      },
    });

    if (data.status && data.status !== existing.status) {
      await tx.surat_keluar_status_histories.create({
        data: {
          surat_keluar_id: existing.id,
          status_lama: existing.status,
          status_baru: data.status,
          keterangan: data.catatanAdmin ?? "Pembaruan status",
          changed_by: BigInt(auth.user.id),
        },
      });
    }

    if (data.keterangan && data.keterangan.trim() !== "" && data.keterangan !== existing.keterangan) {
      await tx.surat_keluar_keterangan_histories.create({
        data: {
          surat_keluar_id: existing.id,
          keterangan: data.keterangan.trim(),
          created_by: BigInt(auth.user.id),
        },
      });
    }
  });

  await auditLog({
    userId: auth.user.id,
    action: "UPDATE_SURAT_KELUAR",
    entityType: "surat_keluar",
    entityId: existing.id,
    oldValues: { status: existing.status },
    newValues: data,
    ipAddress: getClientIp(req),
    userAgent: getUserAgent(req),
  });

  return NextResponse.json({ ok: true });
}
