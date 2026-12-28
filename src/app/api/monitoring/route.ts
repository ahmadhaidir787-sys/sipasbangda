import { NextRequest, NextResponse } from "next/server";
import { z } from "zod";
import { prisma } from "@/lib/prisma";
import { requireApiSession } from "@/lib/rbac";
import { auditLog } from "@/lib/audit";
import { getClientIp, getUserAgent, verifySameOrigin } from "@/lib/http";

const updateMonitoringSchema = z.object({
  disposisiTujuanId: z.number().int().positive(),
  kanalInformasi: z.enum(["SISTEM", "WHATSAPP", "TELEPON", "EMAIL", "RAPAT", "FISIK"]).default("SISTEM"),
  statusBaru: z.enum([
    "DIDISTRIBUSIKAN",
    "DITERIMA_UNIT",
    "DIPROSES",
    "MENUNGGU_VERIFIKASI",
    "SELESAI",
    "TERLAMBAT",
  ]),
  catatan: z.string().trim().min(1, "Catatan perkembangan wajib diisi.").max(5000),
  namaPemberiInformasi: z.string().trim().max(150).nullable().optional(),
});

export async function GET() {
  const auth = await requireApiSession([
    "SUPER_ADMIN",
    "ADMIN_PERSURATAN",
    "ADMIN_MONITORING",
    "VERIFIKATOR",
  ]);
  if ("error" in auth) return auth.error;

  const targets = await prisma.disposisi_tujuan.findMany({
    orderBy: { id: "desc" },
    take: 100,
    include: {
      units: { select: { unit_code: true, unit_name: true } },
      disposisi: {
        include: {
          surat_masuk: {
            select: {
              id: true,
              nomor_agenda: true,
              nomor_surat: true,
              perihal: true,
              asal_nama: true,
            },
          },
        },
      },
      monitoring_updates: {
        orderBy: { tanggal_informasi: "desc" },
        take: 5,
      },
    },
  });

  return NextResponse.json({
    items: targets.map((t) => ({
      id: Number(t.id),
      unitCode: t.units.unit_code,
      unitName: t.units.unit_name,
      status: t.status,
      batasWaktu: t.batas_waktu ? t.batas_waktu.toISOString().slice(0, 10) : null,
      nomorAgenda: t.disposisi.surat_masuk.nomor_agenda,
      nomorSurat: t.disposisi.surat_masuk.nomor_surat,
      perihal: t.disposisi.surat_masuk.perihal,
      asalNama: t.disposisi.surat_masuk.asal_nama,
      updates: t.monitoring_updates.map((u) => ({
        id: Number(u.id),
        tanggalInformasi: u.tanggal_informasi,
        kanalInformasi: u.kanal_informasi,
        statusBaru: u.status_baru,
        catatan: u.catatan,
      })),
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
    "ADMIN_MONITORING",
  ]);
  if ("error" in auth) return auth.error;

  let body: unknown;
  try {
    body = await req.json();
  } catch {
    return NextResponse.json({ error: "Payload JSON tidak valid." }, { status: 400 });
  }

  const parsed = updateMonitoringSchema.safeParse(body);
  if (!parsed.success) {
    return NextResponse.json(
      { error: parsed.error.issues[0]?.message ?? "Data monitoring tidak valid." },
      { status: 400 }
    );
  }

  const data = parsed.data;
  const target = await prisma.disposisi_tujuan.findUnique({
    where: { id: BigInt(data.disposisiTujuanId) },
  });
  if (!target) {
    return NextResponse.json({ error: "Target disposisi tidak ditemukan." }, { status: 404 });
  }

  await prisma.$transaction(async (tx) => {
    await tx.monitoring_updates.create({
      data: {
        disposisi_tujuan_id: target.id,
        tanggal_informasi: new Date(),
        kanal_informasi: data.kanalInformasi,
        status_sebelum: target.status,
        status_baru: data.statusBaru,
        catatan: data.catatan,
        nama_pemberi_informasi: data.namaPemberiInformasi ?? null,
        dicatat_oleh: BigInt(auth.user.id),
      },
    });

    await tx.disposisi_tujuan.update({
      where: { id: target.id },
      data: { status: data.statusBaru },
    });
  });

  await auditLog({
    userId: auth.user.id,
    action: "UPDATE_MONITORING",
    entityType: "disposisi_tujuan",
    entityId: target.id,
    oldValues: { status: target.status },
    newValues: { statusBaru: data.statusBaru, catatan: data.catatan },
    ipAddress: getClientIp(req),
    userAgent: getUserAgent(req),
  });

  return NextResponse.json({ ok: true }, { status: 201 });
}
