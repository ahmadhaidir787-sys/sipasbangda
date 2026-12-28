import { NextRequest, NextResponse } from "next/server";
import { z } from "zod";
import { prisma } from "@/lib/prisma";
import {
  createSessionToken,
  DUMMY_BCRYPT_HASH,
  hashUserAgent,
  SESSION_COOKIE_NAME,
  verifyPassword,
} from "@/lib/auth";
import { auditLog } from "@/lib/audit";
import { getClientIp, getUserAgent, verifySameOrigin } from "@/lib/http";

const loginSchema = z.object({
  identity: z.string().trim().min(1, "Username atau email wajib diisi.").max(190),
  password: z.string().min(1, "Password wajib diisi.").max(128),
});

export async function POST(req: NextRequest) {
  if (!verifySameOrigin(req)) {
    return NextResponse.json({ error: "Origin tidak diizinkan." }, { status: 403 });
  }

  let body: unknown;
  try {
    body = await req.json();
  } catch {
    return NextResponse.json({ error: "Payload JSON tidak valid." }, { status: 400 });
  }

  const parsed = loginSchema.safeParse(body);
  if (!parsed.success) {
    return NextResponse.json(
      { error: parsed.error.issues[0]?.message ?? "Kredensial tidak lengkap." },
      { status: 400 }
    );
  }

  const ipAddress = getClientIp(req);
  const userAgent = getUserAgent(req);
  const fifteenMinAgo = new Date(Date.now() - 15 * 60 * 1000);

  const recentFails = await prisma.audit_logs.count({
    where: {
      action: "LOGIN_FAILED",
      ip_address: ipAddress,
      created_at: { gte: fifteenMinAgo },
    },
  });

  if (recentFails >= 5) {
    return NextResponse.json(
      {
        error:
          "Terlalu banyak percobaan login gagal dari perangkat Anda. Silakan tunggu 15 menit.",
      },
      { status: 429 }
    );
  }

  const { identity, password } = parsed.data;
  const user = await prisma.users.findFirst({
    where: {
      OR: [{ username: identity }, { email: identity }],
    },
    include: {
      user_roles: {
        where: { roles: { is_active: true } },
        include: { roles: true },
      },
    },
  });

  const hashToVerify = user ? user.password : DUMMY_BCRYPT_HASH;
  const isPasswordValid = await verifyPassword(password, hashToVerify);

  if (!user || !user.is_active || user.deleted_at !== null || !isPasswordValid) {
    await auditLog({
      userId: user?.id ?? null,
      action: "LOGIN_FAILED",
      entityType: "auth",
      entityId: user?.id ?? null,
      newValues: { identity },
      ipAddress,
      userAgent,
    });

    return NextResponse.json(
      { error: "Username/email atau password salah, atau akun tidak aktif." },
      { status: 401 }
    );
  }

  const roles = user.user_roles.map((ur) => ur.roles.role_code);
  const token = createSessionToken({
    id: Number(user.id),
    unitId: Number(user.unit_id),
    name: user.name,
    username: user.username,
    email: user.email,
    roles,
    uaHash: hashUserAgent(userAgent),
  });

  await prisma.users.update({
    where: { id: user.id },
    data: { last_login_at: new Date() },
  });

  await auditLog({
    userId: user.id,
    action: "LOGIN_SUCCESS",
    entityType: "auth",
    entityId: user.id,
    newValues: { username: user.username, name: user.name },
    ipAddress,
    userAgent,
  });

  const isHttps =
    req.headers.get("x-forwarded-proto") === "https" ||
    req.nextUrl.protocol === "https:";

  const res = NextResponse.json({
    user: {
      id: Number(user.id),
      unitId: Number(user.unit_id),
      name: user.name,
      username: user.username,
      email: user.email,
      roles,
    },
  });

  res.cookies.set(SESSION_COOKIE_NAME, token, {
    httpOnly: true,
    sameSite: "strict",
    secure: isHttps,
    path: "/",
  });

  return res;
}
