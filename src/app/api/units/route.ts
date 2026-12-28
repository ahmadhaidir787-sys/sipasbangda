import { NextRequest, NextResponse } from "next/server";
import { z } from "zod";
import { prisma } from "@/lib/prisma";
import { requireApiSession } from "@/lib/rbac";
import { auditLog } from "@/lib/audit";
import { getClientIp, getUserAgent, verifySameOrigin } from "@/lib/http";

const createUnitSchema = z.object({
  unitCode: z.string().trim().min(2).max(30).regex(/^[A-Z0-9_]+$/),
  unitName: z.string().trim().min(2).max(180),
  levelUnit: z.enum(["ESELON_I", "ESELON_II", "INTERNAL", "EKSTERNAL"]),
  parentId: z.number().int().positive().nullable().optional(),
  alamat: z.string().trim().max(500).nullable().optional(),
});

export async function GET() {
  const auth = await requireApiSession();
  if ("error" in auth) return auth.error;

  const units = await prisma.units.findMany({
    orderBy: [{ level_unit: "asc" }, { unit_name: "asc" }],
  });

  return NextResponse.json({
    units: units.map((u) => ({
      id: Number(u.id),
      parentId: u.parent_id ? Number(u.parent_id) : null,
      unitCode: u.unit_code,
      unitName: u.unit_name,
      levelUnit: u.level_unit,
      alamat: u.alamat,
      isActive: u.is_active,
    })),
  });
}

export async function POST(req: NextRequest) {
  if (!verifySameOrigin(req)) {
    return NextResponse.json({ error: "Origin tidak diizinkan." }, { status: 403 });
  }
  const auth = await requireApiSession(["SUPER_ADMIN"]);
  if ("error" in auth) return auth.error;

  let body: unknown;
  try {
    body = await req.json();
  } catch {
    return NextResponse.json({ error: "Payload JSON tidak valid." }, { status: 400 });
  }

  const parsed = createUnitSchema.safeParse(body);
  if (!parsed.success) {
    return NextResponse.json(
      { error: parsed.error.issues[0]?.message ?? "Data unit tidak valid." },
      { status: 400 }
    );
  }

  const { unitCode, unitName, levelUnit, parentId, alamat } = parsed.data;
  try {
    const unit = await prisma.units.create({
      data: {
        unit_code: unitCode,
        unit_name: unitName,
        level_unit: levelUnit,
        parent_id: parentId != null ? BigInt(parentId) : null,
        alamat: alamat ?? null,
        is_active: true,
      },
    });

    await auditLog({
      userId: auth.user.id,
      action: "CREATE_UNIT",
      entityType: "units",
      entityId: unit.id,
      newValues: { unitCode, unitName, levelUnit },
      ipAddress: getClientIp(req),
      userAgent: getUserAgent(req),
    });

    return NextResponse.json({ id: Number(unit.id) }, { status: 201 });
  } catch {
    return NextResponse.json(
      { error: "Gagal menambahkan unit. Kode unit mungkin sudah digunakan." },
      { status: 400 }
    );
  }
}
