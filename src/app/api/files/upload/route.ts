import crypto from "crypto";
import fs from "fs/promises";
import path from "path";
import { NextRequest, NextResponse } from "next/server";
import { prisma } from "@/lib/prisma";
import { isOperatorUnit, requireApiSession } from "@/lib/rbac";
import { auditLog } from "@/lib/audit";
import { getClientIp, getUserAgent, verifySameOrigin } from "@/lib/http";
import {
  getUploadsRoot,
  isValidPdfBuffer,
  MAX_UPLOAD_BYTES,
  sanitizeDownloadFilename,
  sha256Hex,
} from "@/lib/files";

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

  const formData = await req.formData();
  const type = String(formData.get("type") ?? "").toUpperCase();
  const entityId = Number(formData.get("entityId") ?? 0);
  const kategoriFile = String(formData.get("kategoriFile") ?? "FINAL").toUpperCase();
  const file = formData.get("file");

  if (!["SURAT_MASUK", "SURAT_KELUAR"].includes(type)) {
    return NextResponse.json({ error: "Jenis arsip tidak valid." }, { status: 400 });
  }
  if (!Number.isInteger(entityId) || entityId < 1) {
    return NextResponse.json({ error: "ID surat tidak valid." }, { status: 400 });
  }
  if (isOperatorUnit(auth.user) && type !== "SURAT_KELUAR") {
    return NextResponse.json(
      { error: "Operator unit hanya dapat mengunggah arsip surat internal unitnya." },
      { status: 403 }
    );
  }
  if (!(file instanceof File)) {
    return NextResponse.json({ error: "Berkas PDF wajib dipilih." }, { status: 400 });
  }
  if (file.size === 0 || file.size > MAX_UPLOAD_BYTES) {
    return NextResponse.json(
      { error: "Ukuran berkas harus antara 1 byte hingga 10 MB." },
      { status: 400 }
    );
  }

  const buffer = Buffer.from(await file.arrayBuffer());
  if (!isValidPdfBuffer(buffer)) {
    return NextResponse.json(
      { error: "Berkas ditolak. Hanya berkas PDF valid (%PDF-) yang diizinkan." },
      { status: 400 }
    );
  }

  if (type === "SURAT_KELUAR") {
    const sk = await prisma.surat_keluar.findUnique({ where: { id: BigInt(entityId) } });
    if (!sk) return NextResponse.json({ error: "Surat keluar tidak ditemukan." }, { status: 404 });
    if (isOperatorUnit(auth.user) && Number(sk.unit_pengolah_id) !== auth.user.unitId) {
      return NextResponse.json({ error: "Akses ditolak untuk unit lain." }, { status: 403 });
    }
  } else {
    const sm = await prisma.surat_masuk.findUnique({ where: { id: BigInt(entityId) } });
    if (!sm) return NextResponse.json({ error: "Surat masuk tidak ditemukan." }, { status: 404 });
  }

  const uploadsRoot = getUploadsRoot();
  await fs.mkdir(uploadsRoot, { recursive: true });
  const storedName = `${crypto.randomUUID()}.pdf`;
  const targetPath = path.resolve(uploadsRoot, storedName);
  if (!targetPath.startsWith(uploadsRoot + path.sep)) {
    return NextResponse.json({ error: "Jalur penyimpanan tidak valid." }, { status: 500 });
  }

  await fs.writeFile(targetPath, buffer);
  const relativePath = `storage/uploads/${storedName}`;
  const hash = sha256Hex(buffer);
  const safeOriginal = sanitizeDownloadFilename(file.name);

  if (type === "SURAT_MASUK") {
    const maxVer = await prisma.surat_masuk_files.aggregate({
      where: { surat_masuk_id: BigInt(entityId), kategori_file: kategoriFile },
      _max: { version_no: true },
    });
    const nextVer = (maxVer._max.version_no ?? 0) + 1;
    await prisma.surat_masuk_files.create({
      data: {
        surat_masuk_id: BigInt(entityId),
        kategori_file: kategoriFile,
        original_name: safeOriginal,
        storage_path: relativePath,
        mime_type: "application/pdf",
        size_bytes: BigInt(buffer.length),
        sha256: hash,
        version_no: nextVer,
        uploaded_by: BigInt(auth.user.id),
      },
    });
  } else {
    const maxVer = await prisma.surat_keluar_files.aggregate({
      where: { surat_keluar_id: BigInt(entityId), kategori_file: kategoriFile },
      _max: { version_no: true },
    });
    const nextVer = (maxVer._max.version_no ?? 0) + 1;
    await prisma.surat_keluar_files.create({
      data: {
        surat_keluar_id: BigInt(entityId),
        kategori_file: kategoriFile,
        original_name: safeOriginal,
        storage_path: relativePath,
        mime_type: "application/pdf",
        size_bytes: BigInt(buffer.length),
        sha256: hash,
        version_no: nextVer,
        uploaded_by: BigInt(auth.user.id),
      },
    });
  }

  await auditLog({
    userId: auth.user.id,
    action: "UPLOAD_FILE",
    entityType: `file_${type}`,
    entityId,
    newValues: { originalName: safeOriginal, sha256: hash, size: buffer.length },
    ipAddress: getClientIp(req),
    userAgent: getUserAgent(req),
  });

  return NextResponse.json({ ok: true, sha256: hash }, { status: 201 });
}
