import { NextRequest, NextResponse } from "next/server";
import { prisma } from "@/lib/prisma";
import { requireApiSession } from "@/lib/rbac";

export async function GET(req: NextRequest) {
  const auth = await requireApiSession();
  if ("error" in auth) return auth.error;
  const { user } = auth;

  const sp = req.nextUrl.searchParams;
  const q = sp.get("q")?.trim() ?? "";
  const moduleSource = sp.get("moduleSource")?.trim() ?? "";
  const status = sp.get("status")?.trim() ?? "";
  const profileIdStr = sp.get("profileId")?.trim() ?? "";
  const limitRaw = Number(sp.get("limit") || "50");
  const limit = Math.min(Math.max(Number.isFinite(limitRaw) ? limitRaw : 50, 1), 100);

  const ownerId = BigInt(user.id);
  const where = {
    owner_user_id: ownerId,
    ...(moduleSource ? { module_source: moduleSource } : {}),
    ...(status ? { status_srikandi: status } : {}),
    ...(profileIdStr && /^\d+$/.test(profileIdStr)
      ? { profile_id: BigInt(profileIdStr) }
      : {}),
    ...(q
      ? {
          OR: [
            { nomor_naskah: { contains: q } },
            { perihal: { contains: q } },
            { pengirim: { contains: q } },
            { penerima: { contains: q } },
            { isi_ringkas: { contains: q } },
            { raw_text: { contains: q } },
          ],
        }
      : {}),
  };

  const [items, totalCount, byModule, byStatus, totalOwnerDocs, totalExtracted] =
    await Promise.all([
      prisma.srikandi_documents.findMany({
        where,
        orderBy: [{ scraped_at: "desc" }, { id: "desc" }],
        take: limit,
        include: {
          srikandi_profiles: { select: { profile_code: true, label: true } },
          _count: { select: { srikandi_attachments: true } },
        },
      }),
      prisma.srikandi_documents.count({ where }),
      prisma.srikandi_documents.groupBy({
        by: ["module_source"],
        where: { owner_user_id: ownerId },
        _count: { _all: true },
      }),
      prisma.srikandi_documents.groupBy({
        by: ["status_srikandi"],
        where: { owner_user_id: ownerId },
        _count: { _all: true },
      }),
      prisma.srikandi_documents.count({ where: { owner_user_id: ownerId } }),
      prisma.srikandi_documents.count({
        where: { owner_user_id: ownerId, raw_text: { not: null } },
      }),
    ]);

  return NextResponse.json({
    total: totalCount,
    analytics: {
      totalDocuments: totalOwnerDocs,
      totalExtractedText: totalExtracted,
      byStatus: byStatus
        .map((s) => ({
          status: s.status_srikandi || "(Tanpa Status)",
          count: s._count._all,
        }))
        .sort((a, b) => b.count - a.count)
        .slice(0, 8),
    },
    summaryByModule: byModule.map((m) => ({
      moduleSource: m.module_source,
      count: m._count._all,
    })),
    items: items.map((d) => ({
      id: Number(d.id),
      profileId: Number(d.profile_id),
      profileCode: d.srikandi_profiles.profile_code,
      profileLabel: d.srikandi_profiles.label,
      moduleSource: d.module_source,
      nomorNaskah: d.nomor_naskah,
      tanggalNaskahRaw: d.tanggal_naskah_raw,
      tanggalSurat: d.tanggal_surat ? d.tanggal_surat.toISOString().slice(0, 10) : null,
      pengirim: d.pengirim,
      penerima: d.penerima,
      perihal: d.perihal,
      sifatNaskah: d.sifat_naskah,
      statusSrikandi: d.status_srikandi,
      detailUrl: d.detail_url,
      attachmentCount: d._count.srikandi_attachments,
      hasExtractedText: Boolean(d.raw_text && d.raw_text.length > 0),
      scrapedAt: d.scraped_at.toISOString(),
      updatedAt: d.updated_at.toISOString(),
    })),
  });
}
