import crypto from "crypto";
import bcrypt from "bcryptjs";
import { cookies, headers } from "next/headers";
import { prisma } from "@/lib/prisma";

export const SESSION_COOKIE_NAME = "SIPASBANGDASESSID";
const INACTIVITY_LIMIT_MS = 30 * 60 * 1000; // 30 menit sesuai standar PHP lama

export interface SessionUser {
  id: number;
  unitId: number;
  name: string;
  username: string;
  email: string | null;
  roles: string[];
  lastActivity: number;
  uaHash: string;
}

function getSessionSecret(): string {
  const secret = process.env.SESSION_SECRET;
  if (!secret || secret.length < 32) {
    throw new Error(
      "SESSION_SECRET belum dikonfigurasi atau kurang dari 32 karakter."
    );
  }
  return secret;
}

export function hashUserAgent(userAgent: string): string {
  return crypto.createHash("sha256").update(userAgent).digest("hex");
}

function signPayload(encodedPayload: string): string {
  const hmac = crypto.createHmac("sha256", getSessionSecret());
  hmac.update(encodedPayload);
  return hmac.digest("base64url");
}

export function createSessionToken(user: Omit<SessionUser, "lastActivity">): string {
  const payload: SessionUser = {
    ...user,
    lastActivity: Date.now(),
  };
  const encoded = Buffer.from(JSON.stringify(payload), "utf8").toString("base64url");
  const sig = signPayload(encoded);
  return `${encoded}.${sig}`;
}

export function verifySessionToken(token: string): SessionUser | null {
  const parts = token.split(".");
  if (parts.length !== 2) return null;
  const [encoded, sig] = parts;
  if (!encoded || !sig) return null;

  const expectedSig = signPayload(encoded);
  const sigBuf = Buffer.from(sig, "utf8");
  const expectedBuf = Buffer.from(expectedSig, "utf8");
  if (sigBuf.length !== expectedBuf.length) return null;
  if (!crypto.timingSafeEqual(sigBuf, expectedBuf)) return null;

  try {
    const parsed = JSON.parse(
      Buffer.from(encoded, "base64url").toString("utf8")
    ) as SessionUser;
    if (!parsed || typeof parsed.id !== "number") return null;
    if (Date.now() - parsed.lastActivity > INACTIVITY_LIMIT_MS) {
      return null;
    }
    return parsed;
  } catch {
    return null;
  }
}

export async function getSession(): Promise<SessionUser | null> {
  const cookieStore = await cookies();
  const token = cookieStore.get(SESSION_COOKIE_NAME)?.value;
  if (!token) return null;

  const session = verifySessionToken(token);
  if (!session) return null;

  const headerStore = await headers();
  const ua = headerStore.get("user-agent") ?? "";
  const currentUaHash = hashUserAgent(ua);
  if (session.uaHash && session.uaHash !== currentUaHash) {
    return null;
  }

  // Pastikan akun masih aktif di database
  const userRow = await prisma.users.findFirst({
    where: { id: BigInt(session.id), deleted_at: null, is_active: true },
    select: {
      id: true,
      unit_id: true,
      name: true,
      username: true,
      email: true,
      user_roles: {
        where: { roles: { is_active: true } },
        select: { roles: { select: { role_code: true } } },
      },
    },
  });

  if (!userRow) return null;

  return {
    id: Number(userRow.id),
    unitId: Number(userRow.unit_id),
    name: userRow.name,
    username: userRow.username,
    email: userRow.email,
    roles: userRow.user_roles.map((ur) => ur.roles.role_code),
    lastActivity: session.lastActivity,
    uaHash: session.uaHash,
  };
}

export async function hashPassword(password: string): Promise<string> {
  return bcrypt.hash(password, 12);
}

export async function verifyPassword(
  password: string,
  hash: string
): Promise<boolean> {
  // Kompatibel dengan hash PHP password_hash ($2y$...) dan Node bcryptjs ($2a$/$2b$)
  const normalized = hash.startsWith("$2y$") ? "$2b$" + hash.slice(4) : hash;
  return bcrypt.compare(password, normalized);
}

export const DUMMY_BCRYPT_HASH =
  "$2b$10$cf17dcb6ff3a6b8c8d2345e6f7a8b9c0d1e2f3a4b5c6d7e8f9a0b";
