import { describe, expect, it, beforeAll } from "vitest";
import bcrypt from "bcryptjs";
import {
  createSessionToken,
  hashPassword,
  hashUserAgent,
  verifyPassword,
  verifySessionToken,
} from "../src/lib/auth";
import { hasAnyRole, hasRole, isOperatorUnit } from "../src/lib/rbac";

beforeAll(() => {
  process.env.SESSION_SECRET = "0123456789abcdef0123456789abcdef0123456789abcdef";
});

describe("Auth & Session Security", () => {
  it("memverifikasi password hash PHP ($2y$) dan Node ($2b$)", async () => {
    const hash = await hashPassword("RahasiaSuperAman123!");
    expect(await verifyPassword("RahasiaSuperAman123!", hash)).toBe(true);
    expect(await verifyPassword("SalahPassword", hash)).toBe(false);

    // Simulasikan prefix $2y$ dari PHP password_hash()
    const phpHash = "$2y$" + hash.slice(4);
    expect(await verifyPassword("RahasiaSuperAman123!", phpHash)).toBe(true);
  });

  it("membuat dan memvalidasi token sesi serta menolak manipulasi", () => {
    const uaHash = hashUserAgent("Mozilla/5.0 Test");
    const token = createSessionToken({
      id: 1,
      unitId: 2,
      name: "Admin",
      username: "admin",
      email: "admin@bangda.go.id",
      roles: ["SUPER_ADMIN"],
      uaHash,
    });

    const verified = verifySessionToken(token);
    expect(verified).not.toBeNull();
    expect(verified?.username).toBe("admin");

    // Manipulasi karakter tanda tangan
    const tampered = token.slice(0, -1) + (token.endsWith("A") ? "B" : "A");
    expect(verifySessionToken(tampered)).toBeNull();
  });

  it("mengevaluasi RBAC dan OPERATOR_UNIT dengan benar", () => {
    const opUser = {
      id: 5,
      unitId: 3,
      name: "Operator",
      username: "op",
      email: null,
      roles: ["OPERATOR_UNIT"],
      lastActivity: Date.now(),
      uaHash: "x",
    };
    expect(hasRole(opUser, "OPERATOR_UNIT")).toBe(true);
    expect(hasAnyRole(opUser, ["SUPER_ADMIN", "ADMIN_PERSURATAN"])).toBe(false);
    expect(isOperatorUnit(opUser)).toBe(true);

    const adminOpUser = { ...opUser, roles: ["OPERATOR_UNIT", "ADMIN_PERSURATAN"] };
    expect(isOperatorUnit(adminOpUser)).toBe(false);
  });
});
