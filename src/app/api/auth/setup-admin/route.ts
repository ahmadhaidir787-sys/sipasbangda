import { NextRequest, NextResponse } from "next/server";
import { z } from "zod";
import { prisma } from "@/lib/prisma";
import { hashPassword } from "@/lib/auth";
import { auditLog } from "@/lib/audit";
import { getClientIp, getUserAgent, verifySameOrigin } from "@/lib/http";

const setupSchema = z.object({
  name: z.string().trim().min(1, "Nama lengkap wajib diisi.").max(150),
  username: z
    .string()
    .trim()
    .min(3, "Username minimal 3 karakter.")
    .max(100)
    .regex(/^[a-zA-Z0-9._-]+$/, "Username hanya boleh huruf, angka, titik, garis bawah, atau hubung."),
  email: z
    .string()
    .trim()
    .email("Format email tidak valid.")
    .max(190)
    .optional()
    .or(z.literal("")),
  password: z.string().min(12, "Password minimal 12 karakter.").max(128),
});

export async function GET() {
  const count = await prisma.users.count({ where: { deleted_at: null } });
  return NextResponse.json({ setupAvailable: count === 0 });
}

export async function POST(req: NextRequest) {
  if (!verifySameOrigin(req)) {
    return NextResponse.json({ error: "Origin tidak diizinkan." }, { status: 403 });
  }

  const count = await prisma.users.count({ where: { deleted_at: null } });
  if (count > 0) {
    return NextResponse.json(
      { error: "Pengguna sudah tersedia. Halaman setup awal tidak dapat digunakan lagi." },
      { status: 403 }
    );
  }

  let body: unknown;
  try {
    body = await req.json();
  } catch {
    return NextResponse.json({ error: "Payload JSON tidak valid." }, { status: 400 });
  }

  const parsed = setupSchema.safeParse(body);
  if (!parsed.success) {
    return NextResponse.json(
      { error: parsed.error.issues[0]?.message ?? "Data tidak valid." },
      { status: 400 }
    );
  }

  const { name, username, email, password } = parsed.data;
  const passwordHash = await hashPassword(password);

  try {
    const createdUser = await prisma.$transaction(async (tx) => {
      const existingCount = await tx.users.count({ where: { deleted_at: null } });
      if (existingCount > 0) {
        throw new Error("ALREADY_INITIALIZED");
      }

      const ditjen = await tx.units.upsert({
        where: { unit_code: "DITJEN_BANGDA" },
        update: {},
        create: {
          unit_code: "DITJEN_BANGDA",
          unit_name: "Direktorat Jenderal Bina Pembangunan Daerah",
          level_unit: "ESELON_I",
          is_active: true,
        },
      });

      const ula = await tx.units.upsert({
        where: { unit_code: "ULA_ADMIN" },
        update: {},
        create: {
          parent_id: ditjen.id,
          unit_code: "ULA_ADMIN",
          unit_name: "Unit Layanan Administrasi",
          level_unit: "INTERNAL",
          is_active: true,
        },
      });

      const superAdminRole = await tx.roles.upsert({
        where: { role_code: "SUPER_ADMIN" },
        update: { is_active: true },
        create: {
          role_code: "SUPER_ADMIN",
          role_name: "Super Admin",
          description: "Pengelola konfigurasi dan akses sistem",
          is_active: true,
        },
      });

      const user = await tx.users.create({
        data: {
          unit_id: ula.id,
          name,
          username,
          email: email && email !== "" ? email : null,
          password: passwordHash,
          is_active: true,
        },
      });

      await tx.user_roles.create({
        data: {
          user_id: user.id,
          role_id: superAdminRole.id,
        },
      });

      return user;
    });

    await auditLog({
      userId: createdUser.id,
      action: "SETUP_SUPER_ADMIN",
      entityType: "users",
      entityId: createdUser.id,
      newValues: { username: createdUser.username, name: createdUser.name },
      ipAddress: getClientIp(req),
      userAgent: getUserAgent(req),
    });

    return NextResponse.json(
      { message: "Akun Super Admin berhasil dibuat. Silakan login." },
      { status: 201 }
    );
  } catch (err) {
    if (err instanceof Error && err.message === "ALREADY_INITIALIZED") {
      return NextResponse.json(
        { error: "Pengguna sudah tersedia." },
        { status: 403 }
      );
    }
    return NextResponse.json(
      { error: "Gagal membuat akun Super Admin." },
      { status: 500 }
    );
  }
}
