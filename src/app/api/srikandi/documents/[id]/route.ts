import { NextRequest, NextResponse } from "next/server";
import { prisma } from "@/lib/prisma";
import { requireApiSession } from "@/lib/rbac";

export async function GET(
  _req: NextRequest,
  context: { params: Promise<{ id: string }> }
) {
  const auth = await requireApiSession();
  if ("error" in auth) return auth.error;
  const { user } = auth;

  const { id } = await context.params;
  if (!/^\d+$/.test(id)) {
    return NextResponse.json({ error: "ID dokumen tidak valid." }, { status: 400 });
  }

  const doc = await prisma.srikandi_documents.findFirst({
    where: {
      id: BigInt(id),
      owner_user_id: BigInt(user.id),
    },
    include: {
      srikandi_profiles: { select: { profile_code: true, label: true } },
      srikandi_attachments: {
        orderBy: { id: "asc" },
      },
    },
  });

  if (!doc) {
    return NextResponse.json(
      { error: "Dokumen SRIKANDI tidak ditemukan." },
      { status: 404 }
    );
  }

  return NextResponse.json({
    id: Number(doc.id),
    profileCode: doc.srikandi_profiles.profile_code,
    profileLabel: doc.srikandi_profiles.label,
    moduleSource: doc.module_source,
    nomorNaskah: doc.nomor_naskah,
    tanggalNaskahRaw: doc.tanggal_naskah_raw,
    tanggalSurat: doc.tanggal_surat ? doc.tanggal_surat.toISOString().slice(0, 10) : null,
    pengirim: doc.pengirim,
    penerima: doc.penerima,
    perihal: doc.perihal,
    sifatNaskah: doc.sifat_naskah,
    statusSrikandi: doc.status_srikandi,
    isiRingkas: doc.isi_ringkas,
    detailUrl: doc.detail_url,
    verifikatorJson: doc.verifikator_json,
    penandatanganJson: doc.penandatangan_json,
    linimasaJson: doc.linimasa_json,
    scrapedAt: doc.scraped_at.toISOString(),
    updatedAt: doc.updated_at.toISOString(),
    attachments: doc.srikandi_attachments.map((a) => ({
      id: Number(a.id),
      filename: a.filename,
      fileType: a.file_type,
      sizeBytes: Number(a.size_bytes),
      isValidPdf: a.is_valid_pdf,
      downloadedAt: a.downloaded_at.toISOString(),
    })),
  });
}
