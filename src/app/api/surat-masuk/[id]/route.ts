import { NextRequest, NextResponse } from "next/server";
import { z } from "zod";
import { prisma } from "@/lib/prisma";
import { requireApiSession } from "@/lib/rbac";
import { auditLog } from "@/lib/audit";
import { getClientIp, getUserAgent, verifySameOrigin } from "@/lib/http";
import { nextSesditjenSequence } from "@/lib/numbering";

const patchSuratMasukSchema = z.object({
  nomorSurat: z.string().trim().min(1).max(180).optional(),
  asalNama: z.string().trim().min(1).max(200).optional(),
  perihal: z.string().trim().min(1).max(500).optional(),
  ringkasan: z.string().trim().max(5000).nullable().optional(),
  arahanMenteri: z.string().trim().max(5000).nullable().optional(),
  arahanSekjenWamen: z.string().trim().max(5000).nullable().optional(),
  sifatSurat: z.enum(["BIASA", "PENTING", "SEGERA", "RAHASIA", "SANGAT_RAHASIA"]).optional(),
  pimpinanPemberiArahan: z.enum(["DIRJEN", "SESDITJEN", "TUPIM", "LAINNYA"]).nullable().optional(),
  status: z
    .enum([
      "DITERIMA",
      "TERVERIFIKASI",
      "DIDISPOSISIKAN",
      "DIPROSES",
      "SELESAI",
      "DIARSIPKAN",
      "DITOLAK",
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
    "ADMIN_DISPOSISI",
    "ADMIN_MONITORING",
    "VERIFIKATOR",
    "KOORDINATOR_VIEWER",
  ]);
  if ("error" in auth) return auth.error;

  const { id } = await context.params;
  const smId = Number(id);
  if (!Number.isInteger(smId) || smId < 1) {
    return NextResponse.json({ error: "ID surat masuk tidak valid." }, { status: 400 });
  }

  const row = await prisma.surat_masuk.findUnique({
    where: { id: BigInt(smId) },
    include: {
      surat_masuk_status_histories: { orderBy: { changed_at: "desc" } },
      surat_masuk_files: { orderBy: { created_at: "desc" } },
    },
  });

  if (!row) {
    return NextResponse.json({ error: "Surat masuk tidak ditemukan." }, { status: 404 });
  }

  return NextResponse.json({
    item: {
      id: Number(row.id),
      nomorAgenda: row.nomor_agenda,
      nomorAgendaSesditjen: row.nomor_agenda_sesditjen,
      nomorSurat: row.nomor_surat,
      tanggalSurat: row.tanggal_surat.toISOString().slice(0, 10),
      tanggalTerima: row.tanggal_terima.toISOString(),
      asalNama: row.asal_nama,
      perihal: row.perihal,
      ringkasan: row.ringkasan,
      arahanMenteri: row.arahan_menteri,
      arahanSekjenWamen: row.arahan_sekjen_wamen,
      sifatSurat: row.sifat_surat,
      pimpinanPemberiArahan: row.pimpinan_pemberi_arahan,
      mediaPenerimaan: row.media_penerimaan,
      perluTindakLanjut: row.perlu_tindak_lanjut,
      status: row.status,
      catatanAdmin: row.catatan_admin,
      histories: row.surat_masuk_status_histories.map((h) => ({
        id: Number(h.id),
        statusLama: h.status_lama,
        statusBaru: h.status_baru,
        catatan: h.keterangan,
        createdAt: h.changed_at,
      })),
      files: row.surat_masuk_files.map((f) => ({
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
  const auth = await requireApiSession(["SUPER_ADMIN", "ADMIN_PERSURATAN", "VERIFIKATOR"]);
  if ("error" in auth) return auth.error;

  const { id } = await context.params;
  const smId = Number(id);
  if (!Number.isInteger(smId) || smId < 1) {
    return NextResponse.json({ error: "ID surat masuk tidak valid." }, { status: 400 });
  }

  let body: unknown;
  try {
    body = await req.json();
  } catch {
    return NextResponse.json({ error: "Payload JSON tidak valid." }, { status: 400 });
  }

  const parsed = patchSuratMasukSchema.safeParse(body);
  if (!parsed.success) {
    return NextResponse.json(
      { error: parsed.error.issues[0]?.message ?? "Data pembaruan tidak valid." },
      { status: 400 }
    );
  }

  const existing = await prisma.surat_masuk.findUnique({ where: { id: BigInt(smId) } });
  if (!existing) {
    return NextResponse.json({ error: "Surat masuk tidak ditemukan." }, { status: 404 });
  }

  const data = parsed.data;
  await prisma.$transaction(async (tx) => {
    let nomorSes = existing.nomor_agenda_sesditjen;
    if (
      data.pimpinanPemberiArahan === "SESDITJEN" &&
      (!nomorSes || nomorSes.trim() === "")
    ) {
      const sesSeq = await nextSesditjenSequence(tx, existing.tahun_agenda);
      nomorSes = sesSeq.nomorAgendaSesditjen;
    }

    await tx.surat_masuk.update({
      where: { id: existing.id },
      data: {
        nomor_surat: data.nomorSurat,
        asal_nama: data.asalNama,
        perihal: data.perihal,
        ringkasan: data.ringkasan,
        arahan_menteri: data.arahanMenteri,
        arahan_sekjen_wamen: data.arahanSekjenWamen,
        sifat_surat: data.sifatSurat,
        pimpinan_pemberi_arahan: data.pimpinanPemberiArahan,
        nomor_agenda_sesditjen: nomorSes,
        status: data.status,
        catatan_admin: data.catatanAdmin,
        verified_by: data.status === "TERVERIFIKASI" ? BigInt(auth.user.id) : undefined,
        verified_at: data.status === "TERVERIFIKASI" ? new Date() : undefined,
      },
    });

    if (data.status && data.status !== existing.status) {
      await tx.surat_masuk_status_histories.create({
        data: {
          surat_masuk_id: existing.id,
          status_lama: existing.status,
          status_baru: data.status,
          keterangan: data.catatanAdmin ?? "Pembaruan status",
          changed_by: BigInt(auth.user.id),
        },
      });
    }
  });

  await auditLog({
    userId: auth.user.id,
    action: "UPDATE_SURAT_MASUK",
    entityType: "surat_masuk",
    entityId: existing.id,
    oldValues: { status: existing.status },
    newValues: data,
    ipAddress: getClientIp(req),
    userAgent: getUserAgent(req),
  });

  return NextResponse.json({ ok: true });
}
