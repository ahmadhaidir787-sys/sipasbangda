import { NextRequest, NextResponse } from "next/server";
import { z } from "zod";
import { prisma } from "@/lib/prisma";
import { requireApiSession } from "@/lib/rbac";
import { auditLog } from "@/lib/audit";
import { getClientIp, getUserAgent, verifySameOrigin } from "@/lib/http";
import { nextSesditjenSequence } from "@/lib/numbering";

const createDisposisiSchema = z.object({
  suratMasukId: z.number().int().positive(),
  tingkatPemberiArahan: z.enum(["DIRJEN", "SESDITJEN", "TUPIM", "LAINNYA"]).default("DIRJEN"),
  namaPemberiArahan: z.string().trim().min(1).max(150),
  jabatanPemberiArahan: z.string().trim().max(180).nullable().optional(),
  instruksi: z.string().trim().min(1, "Instruksi disposisi wajib diisi.").max(5000),
  batasWaktuDefault: z.string().regex(/^\d{4}-\d{2}-\d{2}$/).nullable().optional(),
  tujuanUnitIds: z.array(z.number().int().positive()).min(1, "Pilih minimal 1 unit tujuan."),
});

export async function GET() {
  const auth = await requireApiSession([
    "SUPER_ADMIN",
    "ADMIN_PERSURATAN",
    "ADMIN_DISPOSISI",
    "VERIFIKATOR",
  ]);
  if ("error" in auth) return auth.error;

  const [disposisiList, suratList, units] = await Promise.all([
    prisma.disposisi.findMany({
      orderBy: { id: "desc" },
      take: 50,
      include: {
        surat_masuk: {
          select: {
            id: true,
            nomor_agenda: true,
            nomor_surat: true,
            asal_nama: true,
            perihal: true,
          },
        },
        disposisi_tujuan: {
          include: {
            units: { select: { unit_code: true, unit_name: true } },
          },
        },
      },
    }),
    prisma.surat_masuk.findMany({
      orderBy: { id: "desc" },
      take: 100,
      select: {
        id: true,
        nomor_agenda: true,
        nomor_surat: true,
        asal_nama: true,
        perihal: true,
        status: true,
      },
    }),
    prisma.units.findMany({
      where: { is_active: true, level_unit: { in: ["ESELON_II", "INTERNAL"] } },
      orderBy: { unit_name: "asc" },
      select: { id: true, unit_code: true, unit_name: true },
    }),
  ]);

  return NextResponse.json({
    disposisi: disposisiList.map((d) => ({
      id: Number(d.id),
      suratMasukId: Number(d.surat_masuk_id),
      nomorAgenda: d.surat_masuk.nomor_agenda,
      nomorSurat: d.surat_masuk.nomor_surat,
      asalNama: d.surat_masuk.asal_nama,
      perihal: d.surat_masuk.perihal,
      tingkatPemberiArahan: d.tingkat_pemberi_arahan,
      nomorAgendaSesditjen: d.nomor_agenda_sesditjen,
      tanggalDisposisi: d.tanggal_disposisi.toISOString().slice(0, 10),
      namaPemberiArahan: d.nama_pemberi_arahan,
      instruksi: d.instruksi,
      batasWaktuDefault: d.batas_waktu_default
        ? d.batas_waktu_default.toISOString().slice(0, 10)
        : null,
      tujuan: d.disposisi_tujuan.map((t) => ({
        id: Number(t.id),
        unitCode: t.units.unit_code,
        unitName: t.units.unit_name,
        status: t.status,
      })),
    })),
    suratMasuk: suratList.map((s) => ({
      id: Number(s.id),
      nomorAgenda: s.nomor_agenda,
      nomorSurat: s.nomor_surat,
      asalNama: s.asal_nama,
      perihal: s.perihal,
      status: s.status,
    })),
    units: units.map((u) => ({
      id: Number(u.id),
      unitCode: u.unit_code,
      unitName: u.unit_name,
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
    "ADMIN_DISPOSISI",
  ]);
  if ("error" in auth) return auth.error;

  let body: unknown;
  try {
    body = await req.json();
  } catch {
    return NextResponse.json({ error: "Payload JSON tidak valid." }, { status: 400 });
  }

  const parsed = createDisposisiSchema.safeParse(body);
  if (!parsed.success) {
    return NextResponse.json(
      { error: parsed.error.issues[0]?.message ?? "Data disposisi tidak valid." },
      { status: 400 }
    );
  }

  const data = parsed.data;
  const surat = await prisma.surat_masuk.findUnique({
    where: { id: BigInt(data.suratMasukId) },
  });
  if (!surat) {
    return NextResponse.json({ error: "Surat masuk tidak ditemukan." }, { status: 404 });
  }

  const created = await prisma.$transaction(async (tx) => {
    let nomorSes = surat.nomor_agenda_sesditjen;
    if (
      data.tingkatPemberiArahan === "SESDITJEN" &&
      (!nomorSes || nomorSes.trim() === "")
    ) {
      const sesSeq = await nextSesditjenSequence(tx, surat.tahun_agenda);
      nomorSes = sesSeq.nomorAgendaSesditjen;
    }

    const disp = await tx.disposisi.create({
      data: {
        surat_masuk_id: surat.id,
        tingkat_pemberi_arahan: data.tingkatPemberiArahan,
        nomor_agenda_sesditjen: nomorSes,
        tanggal_disposisi: new Date(),
        nama_pemberi_arahan: data.namaPemberiArahan,
        jabatan_pemberi_arahan: data.jabatanPemberiArahan ?? null,
        instruksi: data.instruksi,
        batas_waktu_default: data.batasWaktuDefault
          ? new Date(`${data.batasWaktuDefault}T00:00:00Z`)
          : null,
        status: "AKTIF",
        dicatat_oleh: BigInt(auth.user.id),
      },
    });

    await tx.disposisi_tujuan.createMany({
      data: data.tujuanUnitIds.map((uid) => ({
        disposisi_id: disp.id,
        unit_id: BigInt(uid),
        batas_waktu: data.batasWaktuDefault
          ? new Date(`${data.batasWaktuDefault}T00:00:00Z`)
          : null,
        status: "DIDISTRIBUSIKAN",
        tanggal_distribusi: new Date(),
      })),
    });

    await tx.surat_masuk.update({
      where: { id: surat.id },
      data: {
        status: "DIDISPOSISIKAN",
        pimpinan_pemberi_arahan: data.tingkatPemberiArahan,
        nomor_agenda_sesditjen: nomorSes,
      },
    });

    await tx.surat_masuk_status_histories.create({
      data: {
        surat_masuk_id: surat.id,
        status_lama: surat.status,
        status_baru: "DIDISPOSISIKAN",
        keterangan: `Disposisi oleh ${data.namaPemberiArahan}`,
        changed_by: BigInt(auth.user.id),
      },
    });

    return disp;
  });

  await auditLog({
    userId: auth.user.id,
    action: "CREATE_DISPOSISI",
    entityType: "disposisi",
    entityId: created.id,
    newValues: {
      suratMasukId: data.suratMasukId,
      tujuanUnitIds: data.tujuanUnitIds,
      tingkat: data.tingkatPemberiArahan,
    },
    ipAddress: getClientIp(req),
    userAgent: getUserAgent(req),
  });

  return NextResponse.json({ id: Number(created.id) }, { status: 201 });
}
