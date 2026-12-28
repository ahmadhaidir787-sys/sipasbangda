import { NextRequest, NextResponse } from "next/server";
import { prisma } from "@/lib/prisma";
import { requireApiSession } from "@/lib/rbac";
import { auditLog } from "@/lib/audit";
import { getClientIp, getUserAgent } from "@/lib/http";
import { buildSrikandiCsv } from "@/lib/srikandi/export";

export async function GET(req: NextRequest) {
  const auth = await requireApiSession();
  if ("error" in auth) return auth.error;
  const { user } = auth;

  const sp = req.nextUrl.searchParams;
  const q = sp.get("q")?.trim() ?? "";
  const moduleSource = sp.get("moduleSource")?.trim() ?? "";
  const status = sp.get("status")?.trim() ?? "";
  const profileIdStr = sp.get("profileId")?.trim() ?? "";

  const docs = await prisma.srikandi_documents.findMany({
    where: {
      owner_user_id: BigInt(user.id),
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
    },
    orderBy: [{ scraped_at: "desc" }, { id: "desc" }],
    take: 2000,
    include: {
      srikandi_profiles: { select: { label: true } },
      _count: { select: { srikandi_attachments: true } },
    },
  });

  const csv = buildSrikandiCsv(
    docs.map((d) => ({
      nomorNaskah: d.nomor_naskah,
      tanggal:
        d.tanggal_naskah_raw ||
        (d.tanggal_surat ? d.tanggal_surat.toISOString().slice(0, 10) : "-"),
      moduleSource: d.module_source,
      perihal: d.perihal,
      pengirim: d.pengirim ?? "-",
      penerima: d.penerima ?? "-",
      statusSrikandi: d.status_srikandi ?? "-",
      profileLabel: d.srikandi_profiles.label,
      attachmentCount: d._count.srikandi_attachments,
      hasExtractedText: Boolean(d.raw_text && d.raw_text.length > 0),
      detailUrl: d.detail_url ?? "",
      scrapedAt: d.scraped_at.toISOString(),
    }))
  );

  await auditLog({
    userId: user.id,
    action: "EXPORT_SRIKANDI_CSV",
    entityType: "srikandi_documents",
    newValues: { count: docs.length, moduleSource: moduleSource || "ALL" },
    ipAddress: getClientIp(req),
    userAgent: getUserAgent(req),
  });

  const dateTag = new Date().toISOString().slice(0, 10);
  return new NextResponse(csv, {
    status: 200,
    headers: {
      "Content-Type": "text/csv; charset=utf-8",
      "Content-Disposition": `attachment; filename="rekap-srikandi-${dateTag}.csv"`,
      "X-Content-Type-Options": "nosniff",
    },
  });
}
