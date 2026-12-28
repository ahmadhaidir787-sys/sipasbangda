import { prisma } from "@/lib/prisma";
import type { Prisma } from "@prisma/client";

export interface AuditLogInput {
  userId?: number | bigint | null;
  action: string;
  entityType: string;
  entityId?: number | bigint | null;
  oldValues?: Prisma.InputJsonValue | null;
  newValues?: Prisma.InputJsonValue | null;
  ipAddress?: string | null;
  userAgent?: string | null;
}

export async function auditLog(input: AuditLogInput): Promise<void> {
  try {
    await prisma.audit_logs.create({
      data: {
        user_id: input.userId != null ? BigInt(input.userId) : null,
        action: input.action.slice(0, 60),
        entity_type: input.entityType.slice(0, 80),
        entity_id: input.entityId != null ? BigInt(input.entityId) : null,
        old_values: input.oldValues ?? undefined,
        new_values: input.newValues ?? undefined,
        ip_address: input.ipAddress ? input.ipAddress.slice(0, 45) : null,
        user_agent: input.userAgent ? input.userAgent.slice(0, 500) : null,
      },
    });
  } catch (err) {
    console.error("Gagal mencatat audit_log:", err);
  }
}
