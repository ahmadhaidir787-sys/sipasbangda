import { requirePageSession } from "@/lib/rbac";
import { prisma } from "@/lib/prisma";
import { AppShell } from "@/components/AppShell";

export default async function LaporanPage() {
  const user = await requirePageSession([
    "SUPER_ADMIN",
    "ADMIN_PERSURATAN",
    "VERIFIKATOR",
    "KOORDINATOR_VIEWER",
  ]);

  const [smByStatus, skByStatus, dispByUnit] = await Promise.all([
    prisma.surat_masuk.groupBy({ by: ["status"], _count: { _all: true } }),
    prisma.surat_keluar.groupBy({ by: ["status"], _count: { _all: true } }),
    prisma.disposisi_tujuan.groupBy({ by: ["status"], _count: { _all: true } }),
  ]);

  return (
    <AppShell user={user} title="Laporan & Rekapitulasi">
      <div className="grid grid-cols-1 md:grid-cols-3 gap-6">
        <div className="bg-white rounded-xl border border-slate-200 p-5">
          <h2 className="font-semibold text-sm mb-3">Rekap Surat Masuk</h2>
          <ul className="space-y-2 text-sm">
            {smByStatus.map((r) => (
              <li key={r.status} className="flex justify-between">
                <span>{r.status}</span>
                <b>{r._count._all}</b>
              </li>
            ))}
          </ul>
        </div>

        <div className="bg-white rounded-xl border border-slate-200 p-5">
          <h2 className="font-semibold text-sm mb-3">Rekap Surat Keluar</h2>
          <ul className="space-y-2 text-sm">
            {skByStatus.map((r) => (
              <li key={r.status} className="flex justify-between">
                <span>{r.status}</span>
                <b>{r._count._all}</b>
              </li>
            ))}
          </ul>
        </div>

        <div className="bg-white rounded-xl border border-slate-200 p-5">
          <h2 className="font-semibold text-sm mb-3">Status Disposisi Unit</h2>
          <ul className="space-y-2 text-sm">
            {dispByUnit.map((r) => (
              <li key={r.status} className="flex justify-between">
                <span>{r.status}</span>
                <b>{r._count._all}</b>
              </li>
            ))}
          </ul>
        </div>
      </div>
    </AppShell>
  );
}
