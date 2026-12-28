import crypto from "crypto";
import fs from "fs/promises";
import path from "path";
import { prisma } from "../src/lib/prisma";

function jsonBigIntReplacer(_key: string, value: unknown): unknown {
  return typeof value === "bigint" ? value.toString() : value;
}

async function main() {
  const backupsDir = path.resolve(process.cwd(), "storage", "backups");
  await fs.mkdir(backupsDir, { recursive: true });

  const [units, roles, users, suratMasuk, suratKeluar, disposisi, auditLogs] =
    await Promise.all([
      prisma.units.findMany(),
      prisma.roles.findMany(),
      prisma.users.findMany({
        select: {
          id: true,
          unit_id: true,
          name: true,
          username: true,
          email: true,
          is_active: true,
          created_at: true,
        },
      }),
      prisma.surat_masuk.findMany(),
      prisma.surat_keluar.findMany(),
      prisma.disposisi.findMany(),
      prisma.audit_logs.findMany({ take: 1000, orderBy: { id: "desc" } }),
    ]);

  const payload = JSON.stringify(
    {
      exportedAt: new Date().toISOString(),
      tables: { units, roles, users, suratMasuk, suratKeluar, disposisi, auditLogs },
    },
    jsonBigIntReplacer,
    2
  );

  const stamp = new Date().toISOString().replace(/[:.]/g, "-");
  const filename = `sipasbangda-snapshot-${stamp}.json`;
  const target = path.join(backupsDir, filename);
  await fs.writeFile(target, payload, "utf8");

  const sha256 = crypto.createHash("sha256").update(payload).digest("hex");
  console.log(
    `[${new Date().toISOString()}] SIPAS-BANGDA BACKUP SUKSES\n` +
      ` - File   : ${filename}\n` +
      ` - Size   : ${Buffer.byteLength(payload)} bytes\n` +
      ` - SHA256 : ${sha256}`
  );
}

main()
  .catch((err) => {
    console.error("Cron backup gagal:", err);
    process.exit(1);
  })
  .finally(async () => {
    await prisma.$disconnect();
  });
