import { redirect } from "next/navigation";
import { NextResponse } from "next/server";
import { getSession, type SessionUser } from "@/lib/auth";

export function hasRole(user: SessionUser, roleCode: string): boolean {
  return user.roles.includes(roleCode);
}

export function hasAnyRole(user: SessionUser, roleCodes: string[]): boolean {
  return roleCodes.some((r) => user.roles.includes(r));
}

export function isOperatorUnit(user: SessionUser): boolean {
  return (
    hasRole(user, "OPERATOR_UNIT") &&
    !hasAnyRole(user, ["SUPER_ADMIN", "ADMIN_PERSURATAN"])
  );
}

export async function requirePageSession(
  allowedRoles?: string[]
): Promise<SessionUser> {
  const session = await getSession();
  if (!session) {
    redirect("/login");
  }
  if (allowedRoles && allowedRoles.length > 0 && !hasAnyRole(session, allowedRoles)) {
    redirect("/?error=forbidden");
  }
  return session;
}

export async function requireApiSession(
  allowedRoles?: string[]
): Promise<{ user: SessionUser } | { error: NextResponse }> {
  const session = await getSession();
  if (!session) {
    return {
      error: NextResponse.json(
        { error: "Sesi tidak valid atau telah berakhir. Silakan login kembali." },
        { status: 401 }
      ),
    };
  }
  if (allowedRoles && allowedRoles.length > 0 && !hasAnyRole(session, allowedRoles)) {
    return {
      error: NextResponse.json(
        { error: "Akses ditolak. Peran Anda tidak memiliki kewenangan." },
        { status: 403 }
      ),
    };
  }
  return { user: session };
}
