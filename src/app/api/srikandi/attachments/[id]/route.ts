import fs from "fs/promises";
import { NextRequest, NextResponse } from "next/server";
import { prisma } from "@/lib/prisma";
import { requireApiSession } from "@/lib/rbac";
import { sanitizeDownloadFilename } from "@/lib/files";
import { resolveSafeSrikandiFilePath } from "@/lib/srikandi/storage";

export async function GET(
  _req: NextRequest,
  context: { params: Promise<{ id: string }> }
) {
  const auth = await requireApiSession();
  if ("error" in auth) return auth.error;
  const { user } = auth;

  const { id } = await context.params;
  if (!/^\d+$/.test(id)) {
    return NextResponse.json({ error: "ID lampiran tidak valid." }, { status: 400 });
  }

  const att = await prisma.srikandi_attachments.findFirst({
    where: {
      id: BigInt(id),
      owner_user_id: BigInt(user.id),
    },
  });

  if (!att) {
    return NextResponse.json(
      { error: "Lampiran tidak ditemukan atau bukan milik Anda." },
      { status: 404 }
    );
  }

  const safePath = resolveSafeSrikandiFilePath(user.id, att.storage_path);
  if (!safePath) {
    return NextResponse.json({ error: "Path berkas tidak valid." }, { status: 403 });
  }

  try {
    const fileBuf = await fs.readFile(safePath);
    const filename = sanitizeDownloadFilename(att.filename);
    return new NextResponse(fileBuf, {
      status: 200,
      headers: {
        "Content-Type": att.is_valid_pdf ? "application/pdf" : "application/octet-stream",
        "Content-Disposition": `inline; filename="${filename}"`,
        "X-Content-Type-Options": "nosniff",
      },
    });
  } catch {
    return NextResponse.json(
      { error: "Berkas lampiran tidak ditemukan di penyimpanan." },
      { status: 404 }
    );
  }
}
