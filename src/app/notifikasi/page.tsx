import { requirePageSession } from "@/lib/rbac";
import { prisma } from "@/lib/prisma";
import { AppShell } from "@/components/AppShell";

export default async function NotifikasiPage() {
  const user = await requirePageSession();

  const items = await prisma.notifications.findMany({
    where: { user_id: BigInt(user.id) },
    orderBy: { created_at: "desc" },
    take: 50,
  });

  return (
    <AppShell user={user} title="Notifikasi">
      <div className="bg-white rounded-xl border border-slate-200 divide-y divide-slate-100">
        {items.length === 0 ? (
          <div className="p-8 text-center text-sm text-slate-500">
            Belum ada notifikasi.
          </div>
        ) : (
          items.map((n) => (
            <div key={n.id.toString()} className="p-4">
              <div className="font-semibold text-sm text-slate-900">{n.title}</div>
              <div className="text-xs text-slate-600 mt-1">{n.message}</div>
            </div>
          ))
        )}
      </div>
    </AppShell>
  );
}
