import { NextRequest, NextResponse } from "next/server";
import { z } from "zod";
import { prisma } from "@/lib/prisma";
import { requireApiSession } from "@/lib/rbac";
import { auditLog } from "@/lib/audit";
import { getClientIp, getUserAgent, verifySameOrigin } from "@/lib/http";
import {
  cancelUiSrikandiLogin,
  startUiSrikandiLogin,
  submitUiSrikandiCredentials,
  submitUiSrikandiOtp,
} from "@/lib/srikandi/login-session";

const authActionSchema = z.discriminatedUnion("step", [
  z.object({
    step: z.literal("init"),
    profileId: z.number().int().positive(),
  }),
  z.object({
    step: z.literal("credentials"),
    loginSessionId: z.string().uuid(),
    username: z.string().trim().min(1, "Username SRIKANDI wajib diisi.").max(150),
    password: z.string().min(1, "Kata sandi wajib diisi.").max(200),
    captchaText: z.string().trim().max(20).optional(),
  }),
  z.object({
    step: z.literal("otp"),
    loginSessionId: z.string().uuid(),
    otpCode: z.string().trim().min(4, "Kode OTP tidak valid.").max(12),
    rememberDevice: z.boolean().default(true),
  }),
  z.object({
    step: z.literal("cancel"),
    loginSessionId: z.string().uuid(),
  }),
]);

export async function POST(req: NextRequest) {
  if (!verifySameOrigin(req)) {
    return NextResponse.json({ error: "Origin tidak diizinkan." }, { status: 403 });
  }
  const auth = await requireApiSession();
  if ("error" in auth) return auth.error;
  const { user } = auth;

  let body: unknown;
  try {
    body = await req.json();
  } catch {
    return NextResponse.json({ error: "Payload JSON tidak valid." }, { status: 400 });
  }

  const parsed = authActionSchema.safeParse(body);
  if (!parsed.success) {
    return NextResponse.json(
      { error: parsed.error.issues[0]?.message ?? "Permintaan login tidak valid." },
      { status: 400 }
    );
  }

  try {
    const data = parsed.data;
    if (data.step === "init") {
      const profile = await prisma.srikandi_profiles.findFirst({
        where: {
          id: BigInt(data.profileId),
          owner_user_id: BigInt(user.id),
        },
      });
      if (!profile) {
        return NextResponse.json(
          { error: "Profil SRIKANDI tidak ditemukan." },
          { status: 404 }
        );
      }
      const res = await startUiSrikandiLogin({
        ownerUserId: user.id,
        profileId: Number(profile.id),
        profileCode: profile.profile_code,
      });
      return NextResponse.json(res);
    }

    if (data.step === "credentials") {
      const res = await submitUiSrikandiCredentials({
        loginSessionId: data.loginSessionId,
        ownerUserId: user.id,
        username: data.username,
        password: data.password,
        captchaText: data.captchaText,
      });
      if (res.status === "SUCCESS") {
        await auditLog({
          userId: user.id,
          action: "SRIKANDI_UI_LOGIN",
          entityType: "srikandi_profiles",
          newValues: { status: "SUCCESS" },
          ipAddress: getClientIp(req),
          userAgent: getUserAgent(req),
        });
      }
      return NextResponse.json(res);
    }

    if (data.step === "otp") {
      const res = await submitUiSrikandiOtp({
        loginSessionId: data.loginSessionId,
        ownerUserId: user.id,
        otpCode: data.otpCode,
        rememberDevice: data.rememberDevice,
      });
      if (res.status === "SUCCESS") {
        await auditLog({
          userId: user.id,
          action: "SRIKANDI_UI_OTP_LOGIN",
          entityType: "srikandi_profiles",
          newValues: { status: "SUCCESS" },
          ipAddress: getClientIp(req),
          userAgent: getUserAgent(req),
        });
      }
      return NextResponse.json(res);
    }

    await cancelUiSrikandiLogin(data.loginSessionId, user.id);
    return NextResponse.json({ ok: true });
  } catch (err) {
    return NextResponse.json(
      {
        error:
          err instanceof Error
            ? err.message
            : "Gagal memproses autentikasi SRIKANDI.",
      },
      { status: 400 }
    );
  }
}
