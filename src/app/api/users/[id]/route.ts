import { NextRequest, NextResponse } from "next/server";
import { z } from "zod";
import { prisma } from "@/lib/prisma";
import { requireApiSession } from "@/lib/rbac";
import { auditLog } from "@/lib/audit";
import { getClientIp, getUserAgent, verifySameOrigin } from "@/lib/http";

const patchUserSchema = z.object({
  isActive: z.boolean().optional(),
  unitId: z.number().int().positive().optional(),
  roleCodes: z.array(z.string().min(1)).optional(),
});

export async function PATCH(
  req: NextRequest,
  context: { params: Promise<{ id: string }> }
) {
  if (!verifySameOrigin(req)) {
    return NextResponse.json({ error: "Origin tidak diizinkan." }, { status: 403 });
  }
  const auth = await requireApiSession(["SUPER_ADMIN"]);
  if ("error" in auth) return auth.error;

  const { id } = await context.params;
  const targetId = Number(id);
  if (!Number.isInteger(targetId) || targetId < 1) {
    return NextResponse.json({ error: "ID pengguna tidak valid." }, { status: 400 });
  }

  let body: unknown;
  try {
    body = await req.json();
  } catch {
    return NextResponse.json({ error: "Payload JSON tidak valid." }, { status: 400 });
  }

  const parsed = patchUserSchema.safeParse(body);
  if (!parsed.success) {
    return NextResponse.json({ error: "Data pembaruan tidak valid." }, { status: 400 });
  }

  if (parsed.data.isActive === false && targetId === auth.user.id) {
    return NextResponse.json(
      { error: "Anda tidak dapat menonaktifkan akun Anda sendiri." },
      { status: 400 }
    );
  }

  await prisma.$transaction(async (tx) => {
    await tx.users.update({
      where: { id: BigInt(targetId) },
      data: {
        is_active: parsed.data.isActive,
        unit_id: parsed.data.unitId != null ? BigInt(parsed.data.unitId) : undefined,
      },
    });

    if (parsed.data.roleCodes && parsed.data.roleCodes.length > 0) {
      const roles = await tx.roles.findMany({
        where: { role_code: { in: parsed.data.roleCodes }, is_active: true },
      });
      if (roles.length > 0) {
        await tx.user_roles.deleteMany({ where: { user_id: BigInt(targetId) } });
        await tx.user_roles.createMany({
          data: roles.map((r) => ({ user_id: BigInt(targetId), role_id: r.id })),
        });
      }
    }
  });

  await auditLog({
    userId: auth.user.id,
    action: "UPDATE_USER",
    entityType: "users",
    entityId: targetId,
    newValues: parsed.data,
    ipAddress: getClientIp(req),
    userAgent: getUserAgent(req),
  });

  return NextResponse.json({ ok: true });
}
