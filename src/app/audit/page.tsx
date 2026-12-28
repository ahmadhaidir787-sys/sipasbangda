import { requirePageSession } from "@/lib/rbac";
import { prisma } from "@/lib/prisma";
import { AppShell } from "@/components/AppShell";

export default async function AuditPage() {
  const user = await requirePageSession(["SUPER_ADMIN", "VERIFIKATOR"]);

  const logs = await prisma.audit_logs.findMany({
    orderBy: { id: "desc" },
    take: 100,
    include: { users: { select: { username: true, name: true } } },
  });

  return (
    <AppShell user={user} title="Log Aktivitas Sistem">
      <div className="bg-white rounded-xl border border-slate-200 overflow-hidden">
        <div className="overflow-x-auto">
          <table className="w-full text-xs text-left">
            <thead className="bg-slate-50 text-slate-600 uppercase">
              <tr>
                <th className="px-4 py-3">Waktu</th>
                <th className="px-4 py-3">Pengguna</th>
                <th className="px-4 py-3">Aksi</th>
                <th className="px-4 py-3">Entitas</th>
                <th className="px-4 py-3">IP Address</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100">
              {logs.map((l) => (
                <tr key={l.id.toString()}>
                  <td className="px-4 py-2.5 whitespace-nowrap">
                    {l.created_at.toISOString()}
                  </td>
                  <td className="px-4 py-2.5">{l.users?.username ?? "SYSTEM"}</td>
                  <td className="px-4 py-2.5 font-mono font-semibold">{l.action}</td>
                  <td className="px-4 py-2.5">
                    {l.entity_type} {l.entity_id ? `#${l.entity_id}` : ""}
                  </td>
                  <td className="px-4 py-2.5 font-mono">{l.ip_address ?? "-"}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </div>
    </AppShell>
  );
}
