import { NextRequest, NextResponse } from "next/server";
import { z } from "zod";
import { prisma } from "@/lib/prisma";
import { hasRole, requireApiSession } from "@/lib/rbac";
import { auditLog } from "@/lib/audit";
import { getClientIp, getUserAgent, verifySameOrigin } from "@/lib/http";
import {
  checkSrikandiSession,
  syncSrikandiModule,
} from "@/lib/srikandi/scraper";

const triggerSyncSchema = z.object({
  profileId: z.number().int().positive(),
  action: z.enum(["check_session", "sync"]).default("sync"),
  moduleSource: z
    .enum(["verifikasi_naskah", "surat_masuk", "surat_keluar", "disposisi"])
    .default("verifikasi_naskah"),
  maxPages: z.number().int().min(1).max(5).default(1),
  fetchDetails: z.boolean().default(true),
  downloadAttachments: z.boolean().default(false),
});

export async function GET(req: NextRequest) {
  const auth = await requireApiSession();
  if ("error" in auth) return auth.error;
  const { user } = auth;

  const scopeAll =
    req.nextUrl.searchParams.get("scope") === "all" &&
    hasRole(user, "SUPER_ADMIN");

  const runs = await prisma.srikandi_sync_runs.findMany({
    where: scopeAll ? {} : { owner_user_id: BigInt(user.id) },
    orderBy: { started_at: "desc" },
    take: 30,
    include: {
      users: { select: { name: true, username: true } },
      srikandi_profiles: { select: { profile_code: true, label: true } },
    },
  });

  return NextResponse.json({
    runs: runs.map((r) => ({
      id: Number(r.id),
      ownerName: r.users.name,
      ownerUsername: r.users.username,
      profileCode: r.srikandi_profiles.profile_code,
      profileLabel: r.srikandi_profiles.label,
      moduleSource: r.module_source,
      status: r.status,
      totalFetched: r.total_fetched,
      newItems: r.new_items,
      updatedItems: r.updated_items,
      errorMessage: r.error_message,
      startedAt: r.started_at.toISOString(),
      finishedAt: r.finished_at ? r.finished_at.toISOString() : null,
    })),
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

  const parsed = triggerSyncSchema.safeParse(body);
  if (!parsed.success) {
    return NextResponse.json(
      { error: parsed.error.issues[0]?.message ?? "Parameter sinkronisasi tidak valid." },
      { status: 400 }
    );
  }

  const profile = await prisma.srikandi_profiles.findFirst({
    where: {
      id: BigInt(parsed.data.profileId),
      owner_user_id: BigInt(user.id),
    },
  });

  if (!profile) {
    return NextResponse.json(
      { error: "Profil SRIKANDI tidak ditemukan atau bukan milik Anda." },
      { status: 404 }
    );
  }

  if (parsed.data.action === "check_session") {
    const result = await checkSrikandiSession(user.id, profile.profile_code);
    await auditLog({
      userId: user.id,
      action: "CHECK_SRIKANDI_SESSION",
      entityType: "srikandi_profiles",
      entityId: profile.id,
      newValues: { valid: result.valid },
      ipAddress: getClientIp(req),
      userAgent: getUserAgent(req),
    });
    return NextResponse.json({ action: "check_session", result });
  }

  const result = await syncSrikandiModule({
    ownerUserId: user.id,
    profileId: Number(profile.id),
    profileCode: profile.profile_code,
    moduleSource: parsed.data.moduleSource,
    maxPages: parsed.data.maxPages,
    fetchDetails: parsed.data.fetchDetails,
    downloadAttachments: parsed.data.downloadAttachments,
  });

  await auditLog({
    userId: user.id,
    action: "SYNC_SRIKANDI_MODULE",
    entityType: "srikandi_sync_runs",
    entityId: result.runId,
    newValues: {
      profileCode: profile.profile_code,
      moduleSource: parsed.data.moduleSource,
      status: result.status,
      totalFetched: result.totalFetched,
    },
    ipAddress: getClientIp(req),
    userAgent: getUserAgent(req),
  });

  return NextResponse.json({ action: "sync", result });
}
