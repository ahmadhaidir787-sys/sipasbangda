import { NextRequest, NextResponse } from "next/server";
import { z } from "zod";
import { prisma } from "@/lib/prisma";
import { hasRole, requireApiSession } from "@/lib/rbac";
import { auditLog } from "@/lib/audit";
import { getClientIp, getUserAgent, verifySameOrigin } from "@/lib/http";
import { sanitizeProfileCode } from "@/lib/srikandi/storage";

const createProfileSchema = z.object({
  profileCode: z
    .string()
    .trim()
    .min(1, "Kode profil wajib diisi.")
    .max(60)
    .regex(
      /^[a-zA-Z0-9_-]+$/,
      "Kode profil hanya boleh huruf, angka, garis bawah, atau tanda hubung."
    ),
  label: z.string().trim().min(1, "Label profil wajib diisi.").max(150),
  unitKerja: z.string().trim().max(200).nullable().optional(),
});

export async function GET() {
  const auth = await requireApiSession();
  if ("error" in auth) return auth.error;
  const { user } = auth;

  const ownProfiles = await prisma.srikandi_profiles.findMany({
    where: { owner_user_id: BigInt(user.id) },
    orderBy: { id: "asc" },
    include: {
      _count: { select: { srikandi_documents: true } },
    },
  });

  let adminOverview: Array<{
    id: number;
    ownerUserId: number;
    ownerName: string;
    ownerUsername: string;
    profileCode: string;
    label: string;
    sessionStatus: string;
    lastCheckedAt: string | null;
    lastSyncAt: string | null;
    documentCount: number;
  }> = [];

  if (hasRole(user, "SUPER_ADMIN")) {
    const allProfiles = await prisma.srikandi_profiles.findMany({
      orderBy: [{ last_sync_at: "desc" }, { id: "asc" }],
      include: {
        users: { select: { id: true, name: true, username: true } },
        _count: { select: { srikandi_documents: true } },
      },
    });
    adminOverview = allProfiles.map((p) => ({
      id: Number(p.id),
      ownerUserId: Number(p.owner_user_id),
      ownerName: p.users.name,
      ownerUsername: p.users.username,
      profileCode: p.profile_code,
      label: p.label,
      sessionStatus: p.session_status,
      lastCheckedAt: p.last_checked_at ? p.last_checked_at.toISOString() : null,
      lastSyncAt: p.last_sync_at ? p.last_sync_at.toISOString() : null,
      documentCount: p._count.srikandi_documents,
    }));
  }

  return NextResponse.json({
    profiles: ownProfiles.map((p) => ({
      id: Number(p.id),
      profileCode: p.profile_code,
      label: p.label,
      unitKerja: p.unit_kerja,
      sessionStatus: p.session_status,
      lastCheckedAt: p.last_checked_at ? p.last_checked_at.toISOString() : null,
      lastSyncAt: p.last_sync_at ? p.last_sync_at.toISOString() : null,
      documentCount: p._count.srikandi_documents,
    })),
    adminOverview,
  });
}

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

  const parsed = createProfileSchema.safeParse(body);
  if (!parsed.success) {
    return NextResponse.json(
      { error: parsed.error.issues[0]?.message ?? "Data profil tidak valid." },
      { status: 400 }
    );
  }

  const safeCode = sanitizeProfileCode(parsed.data.profileCode);
  const profile = await prisma.srikandi_profiles.upsert({
    where: {
      owner_user_id_profile_code: {
        owner_user_id: BigInt(user.id),
        profile_code: safeCode,
      },
    },
    create: {
      owner_user_id: BigInt(user.id),
      profile_code: safeCode,
      label: parsed.data.label,
      unit_kerja: parsed.data.unitKerja ?? null,
    },
    update: {
      label: parsed.data.label,
      unit_kerja: parsed.data.unitKerja ?? null,
      updated_at: new Date(),
    },
  });

  await auditLog({
    userId: user.id,
    action: "UPSERT_SRIKANDI_PROFILE",
    entityType: "srikandi_profiles",
    entityId: profile.id,
    newValues: { profileCode: safeCode, label: parsed.data.label },
    ipAddress: getClientIp(req),
    userAgent: getUserAgent(req),
  });

  return NextResponse.json({
    id: Number(profile.id),
    profileCode: profile.profile_code,
    label: profile.label,
    unitKerja: profile.unit_kerja,
    sessionStatus: profile.session_status,
  });
}
