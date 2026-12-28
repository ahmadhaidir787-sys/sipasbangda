import { NextRequest, NextResponse } from "next/server";
import { z } from "zod";
import { prisma } from "@/lib/prisma";
import { requireApiSession } from "@/lib/rbac";
import { auditLog } from "@/lib/audit";
import { getClientIp, getUserAgent, verifySameOrigin } from "@/lib/http";
import { nextSesditjenSequence, nextSuratMasukSequence } from "@/lib/numbering";

const createSuratMasukSchema = z.object({
  nomorSurat: z.string().trim().min(1, "Nomor surat wajib diisi.").max(180),
  tanggalSurat: z.string().regex(/^\d{4}-\d{2}-\d{2}$/, "Format tanggal surat YYYY-MM-DD."),
  tanggalTerima: z.string().optional(),
  asalNama: z.string().trim().min(1, "Asal surat wajib diisi.").max(200),
  asalUnitId: z.number().int().positive().nullable().optional(),
  perihal: z.string().trim().min(1, "Perihal wajib diisi.").max(500),
  ringkasan: z.string().trim().max(5000).nullable().optional(),
  arahanMenteri: z.string().trim().max(5000).nullable().optional(),
  arahanSekjenWamen: z.string().trim().max(5000).nullable().optional(),
  sifatSurat: z.enum(["BIASA", "PENTING", "SEGERA", "RAHASIA", "SANGAT_RAHASIA"]).default("BIASA"),
  pimpinanPemberiArahan: z.enum(["DIRJEN", "SESDITJEN", "TUPIM", "LAINNYA"]).nullable().optional(),
  mediaPenerimaan: z.enum(["FISIK", "EMAIL", "SRIKANDI", "LAINNYA"]).default("FISIK"),
  perluTindakLanjut: z.boolean().default(true),
  catatanAdmin: z.string().trim().max(2000).nullable().optional(),
});

export async function GET(req: NextRequest) {
  const auth = await requireApiSession([
    "SUPER_ADMIN",
    "ADMIN_PERSURATAN",
    "ADMIN_DISPOSISI",
    "ADMIN_MONITORING",
    "VERIFIKATOR",
    "KOORDINATOR_VIEWER",
  ]);
  if ("error" in auth) return auth.error;

  const q = req.nextUrl.searchParams.get("q")?.trim() ?? "";
  const status = req.nextUrl.searchParams.get("status")?.trim() ?? "";

  const items = await prisma.surat_masuk.findMany({
    where: {
      AND: [
        status ? { status } : {},
        q
          ? {
              OR: [
                { nomor_agenda: { contains: q } },
                { nomor_surat: { contains: q } },
                { perihal: { contains: q } },
                { asal_nama: { contains: q } },
              ],
            }
          : {},
      ],
    },
    orderBy: [{ tanggal_terima: "desc" }, { id: "desc" }],
    take: 100,
  });

  return NextResponse.json({
    items: items.map((s) => ({
      id: Number(s.id),
      nomorAgenda: s.nomor_agenda,
      nomorAgendaSesditjen: s.nomor_agenda_sesditjen,
      nomorSurat: s.nomor_surat,
      tanggalSurat: s.tanggal_surat.toISOString().slice(0, 10),
      tanggalTerima: s.tanggal_terima.toISOString(),
      asalNama: s.asal_nama,
      perihal: s.perihal,
      sifatSurat: s.sifat_surat,
      pimpinanPemberiArahan: s.pimpinan_pemberi_arahan,
      mediaPenerimaan: s.media_penerimaan,
      status: s.status,
      perluTindakLanjut: s.perlu_tindak_lanjut,
    })),
  });
}

export async function POST(req: NextRequest) {
  if (!verifySameOrigin(req)) {
    return NextResponse.json({ error: "Origin tidak diizinkan." }, { status: 403 });
  }
  const auth = await requireApiSession(["SUPER_ADMIN", "ADMIN_PERSURATAN"]);
  if ("error" in auth) return auth.error;

  let body: unknown;
  try {
    body = await req.json();
  } catch {
    return NextResponse.json({ error: "Payload JSON tidak valid." }, { status: 400 });
  }

  const parsed = createSuratMasukSchema.safeParse(body);
  if (!parsed.success) {
    return NextResponse.json(
      { error: parsed.error.issues[0]?.message ?? "Data surat masuk tidak valid." },
      { status: 400 }
    );
  }

  const data = parsed.data;
  const now = new Date();
  const tanggalTerima = data.tanggalTerima ? new Date(data.tanggalTerima) : now;
  const tahun = tanggalTerima.getFullYear();

  const created = await prisma.$transaction(async (tx) => {
    const seq = await nextSuratMasukSequence(tx, tahun);
    let nomorSes: string | null = null;
    if (data.pimpinanPemberiArahan === "SESDITJEN") {
      const sesSeq = await nextSesditjenSequence(tx, tahun);
      nomorSes = sesSeq.nomorAgendaSesditjen;
    }

    const row = await tx.surat_masuk.create({
      data: {
        nomor_agenda: seq.nomorAgenda,
        tahun_agenda: tahun,
        urutan_agenda: seq.urutan,
        nomor_surat: data.nomorSurat,
        tanggal_surat: new Date(`${data.tanggalSurat}T00:00:00Z`),
        tanggal_terima: tanggalTerima,
        asal_nama: data.asalNama,
        asal_unit_id: data.asalUnitId != null ? BigInt(data.asalUnitId) : null,
        perihal: data.perihal,
        ringkasan: data.ringkasan ?? null,
        arahan_menteri: data.arahanMenteri ?? null,
        arahan_sekjen_wamen: data.arahanSekjenWamen ?? null,
        sifat_surat: data.sifatSurat,
        pimpinan_pemberi_arahan: data.pimpinanPemberiArahan ?? null,
        nomor_agenda_sesditjen: nomorSes,
        media_penerimaan: data.mediaPenerimaan,
        perlu_tindak_lanjut: data.perluTindakLanjut,
        status: "DITERIMA",
        catatan_admin: data.catatanAdmin ?? null,
        created_by: BigInt(auth.user.id),
      },
    });

    await tx.surat_masuk_status_histories.create({
      data: {
        surat_masuk_id: row.id,
        status_lama: null,
        status_baru: "DITERIMA",
        keterangan: "Registrasi surat masuk",
        changed_by: BigInt(auth.user.id),
      },
    });

    return row;
  });

  await auditLog({
    userId: auth.user.id,
    action: "CREATE_SURAT_MASUK",
    entityType: "surat_masuk",
    entityId: created.id,
    newValues: { nomorAgenda: created.nomor_agenda, nomorSurat: created.nomor_surat },
    ipAddress: getClientIp(req),
    userAgent: getUserAgent(req),
  });

  return NextResponse.json(
    { id: Number(created.id), nomorAgenda: created.nomor_agenda },
    { status: 201 }
  );
}
