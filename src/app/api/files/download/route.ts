import fs from "fs/promises";
import { NextRequest, NextResponse } from "next/server";
import { prisma } from "@/lib/prisma";
import { hasAnyRole, isOperatorUnit, requireApiSession } from "@/lib/rbac";
import { auditLog } from "@/lib/audit";
import { getClientIp, getUserAgent } from "@/lib/http";
import { resolveSafeUploadPath, sanitizeDownloadFilename } from "@/lib/files";

export async function GET(req: NextRequest) {
  const auth = await requireApiSession();
  if ("error" in auth) return auth.error;

  const type = (req.nextUrl.searchParams.get("type") ?? "").toUpperCase();
  const id = Number(req.nextUrl.searchParams.get("id") ?? 0);

  if (!Number.isInteger(id) || id < 1) {
    return NextResponse.json({ error: "Permintaan dokumen tidak valid." }, { status: 400 });
  }
  if (!["SURAT_MASUK", "SURAT_KELUAR"].includes(type)) {
    return NextResponse.json({ error: "Jenis dokumen tidak valid." }, { status: 400 });
  }
  if (isOperatorUnit(auth.user) && type !== "SURAT_KELUAR") {
    return NextResponse.json(
      { error: "Akses dokumen dibatasi hanya untuk surat internal unit Anda." },
      { status: 403 }
    );
  }

  let originalName = "";
  let storagePath = "";
  let sifatSurat = "BIASA";

  if (type === "SURAT_MASUK") {
    const f = await prisma.surat_masuk_files.findUnique({
      where: { id: BigInt(id) },
      include: { surat_masuk: { select: { sifat_surat: true } } },
    });
    if (!f) return NextResponse.json({ error: "Dokumen tidak ditemukan." }, { status: 404 });
    originalName = f.original_name;
    storagePath = f.storage_path;
    sifatSurat = f.surat_masuk.sifat_surat;
  } else {
    const f = await prisma.surat_keluar_files.findUnique({
      where: { id: BigInt(id) },
      include: {
        surat_keluar: { select: { sifat_surat: true, unit_pengolah_id: true } },
      },
    });
    if (!f) return NextResponse.json({ error: "Dokumen tidak ditemukan." }, { status: 404 });
    if (
      isOperatorUnit(auth.user) &&
      Number(f.surat_keluar.unit_pengolah_id) !== auth.user.unitId
    ) {
      return NextResponse.json(
        { error: "Anda tidak berwenang mengunduh dokumen milik unit lain." },
        { status: 403 }
      );
    }
    originalName = f.original_name;
    storagePath = f.storage_path;
    sifatSurat = f.surat_keluar.sifat_surat;
  }

  if (
    ["RAHASIA", "SANGAT_RAHASIA"].includes(sifatSurat) &&
    !hasAnyRole(auth.user, ["SUPER_ADMIN", "ADMIN_PERSURATAN", "VERIFIKATOR"])
  ) {
    return NextResponse.json(
      { error: "Dokumen dengan klasifikasi terbatas hanya dapat diakses petugas berwenang." },
      { status: 403 }
    );
  }

  const safePath = resolveSafeUploadPath(storagePath);
  if (!safePath) {
    return NextResponse.json({ error: "Lokasi dokumen tidak valid." }, { status: 404 });
  }

  let fileBuf: Buffer;
  try {
    fileBuf = await fs.readFile(safePath);
  } catch {
    return NextResponse.json({ error: "File arsip tidak tersedia." }, { status: 404 });
  }

  await auditLog({
    userId: auth.user.id,
    action: "DOWNLOAD_FILE",
    entityType: `file_${type}`,
    entityId: id,
    newValues: { filename: originalName, sifat: sifatSurat },
    ipAddress: getClientIp(req),
    userAgent: getUserAgent(req),
  });

  const downloadName = sanitizeDownloadFilename(originalName);
  return new NextResponse(new Uint8Array(fileBuf), {
    status: 200,
    headers: {
      "Content-Type": "application/pdf",
      "Content-Length": String(fileBuf.length),
      "Content-Disposition": `attachment; filename="${downloadName}"`,
      "X-Content-Type-Options": "nosniff",
      "Cache-Control": "private, no-store, max-age=0",
    },
  });
}
