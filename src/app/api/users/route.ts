import { NextRequest, NextResponse } from "next/server";
import { z } from "zod";
import { prisma } from "@/lib/prisma";
import { hashPassword } from "@/lib/auth";
import { requireApiSession } from "@/lib/rbac";
import { auditLog } from "@/lib/audit";
import { getClientIp, getUserAgent, verifySameOrigin } from "@/lib/http";

const createUserSchema = z.object({
  name: z.string().trim().min(1, "Nama wajib diisi.").max(150),
  username: z
    .string()
    .trim()
    .min(3)
    .max(100)
    .regex(/^[a-zA-Z0-9._-]+$/, "Username tidak valid."),
  email: z.string().trim().email().max(190).optional().or(z.literal("")),
  password: z.string().min(12, "Password minimal 12 karakter.").max(128),
  unitId: z.number().int().positive(),
  roleCodes: z.array(z.string().min(1)).min(1, "Pilih minimal 1 peran."),
});

export async function GET() {
  const auth = await requireApiSession(["SUPER_ADMIN"]);
  if ("error" in auth) return auth.error;

  const [users, roles, units] = await Promise.all([
    prisma.users.findMany({
      where: { deleted_at: null },
      orderBy: { id: "asc" },
      select: {
        id: true,
        unit_id: true,
        name: true,
        username: true,
        email: true,
        is_active: true,
        last_login_at: true,
        created_at: true,
        units: { select: { id: true, unit_code: true, unit_name: true } },
        user_roles: {
          include: {
            roles: { select: { role_code: true, role_name: true } },
          },
        },
      },
    }),
    prisma.roles.findMany({
      where: { is_active: true },
      orderBy: { id: "asc" },
      select: { id: true, role_code: true, role_name: true, description: true },
    }),
    prisma.units.findMany({
      where: { is_active: true },
      orderBy: { unit_name: "asc" },
      select: { id: true, unit_code: true, unit_name: true, level_unit: true },
    }),
  ]);

  return NextResponse.json({
    users: users.map((u) => ({
      id: Number(u.id),
      unitId: Number(u.unit_id),
      unitName: u.units.unit_name,
      unitCode: u.units.unit_code,
      name: u.name,
      username: u.username,
      email: u.email,
      isActive: u.is_active,
      lastLoginAt: u.last_login_at,
      roles: u.user_roles.map((ur) => ({
        code: ur.roles.role_code,
        name: ur.roles.role_name,
      })),
    })),
    roles: roles.map((r) => ({
      id: Number(r.id),
      code: r.role_code,
      name: r.role_name,
      description: r.description,
    })),
    units: units.map((un) => ({
      id: Number(un.id),
      code: un.unit_code,
      name: un.unit_name,
      level: un.level_unit,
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

  const parsed = createUserSchema.safeParse(body);
  if (!parsed.success) {
    return NextResponse.json(
      { error: parsed.error.issues[0]?.message ?? "Data pengguna tidak valid." },
      { status: 400 }
    );
  }

  const { name, username, email, password, unitId, roleCodes } = parsed.data;
  const passwordHash = await hashPassword(password);

  try {
    const created = await prisma.$transaction(async (tx) => {
      const roleRows = await tx.roles.findMany({
        where: { role_code: { in: roleCodes }, is_active: true },
      });
      if (roleRows.length === 0) {
        throw new Error("INVALID_ROLES");
      }

      const user = await tx.users.create({
        data: {
          unit_id: BigInt(unitId),
          name,
          username,
          email: email && email !== "" ? email : null,
          password: passwordHash,
          is_active: true,
        },
      });

      await tx.user_roles.createMany({
        data: roleRows.map((r) => ({ user_id: user.id, role_id: r.id })),
      });

      return user;
    });

    await auditLog({
      userId: auth.user.id,
      action: "CREATE_USER",
      entityType: "users",
      entityId: created.id,
      newValues: { username, name, unitId, roleCodes },
      ipAddress: getClientIp(req),
      userAgent: getUserAgent(req),
    });

    return NextResponse.json({ id: Number(created.id) }, { status: 201 });
  } catch (err) {
    if (err instanceof Error && err.message === "INVALID_ROLES") {
      return NextResponse.json({ error: "Peran tidak ditemukan." }, { status: 400 });
    }
    return NextResponse.json(
      { error: "Gagal menambah pengguna. Username/email mungkin sudah digunakan." },
      { status: 400 }
    );
  }
}
