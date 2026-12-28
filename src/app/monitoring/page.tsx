import { requirePageSession } from "@/lib/rbac";
import { AppShell } from "@/components/AppShell";
import MonitoringClient from "./MonitoringClient";

export default async function MonitoringPage() {
  const user = await requirePageSession([
    "SUPER_ADMIN",
    "ADMIN_PERSURATAN",
    "ADMIN_MONITORING",
    "VERIFIKATOR",
  ]);
  const canUpdate = user.roles.some((r) =>
    ["SUPER_ADMIN", "ADMIN_PERSURATAN", "ADMIN_MONITORING"].includes(r)
  );
  return (
    <AppShell user={user} title="Monitoring Tindak Lanjut">
      <MonitoringClient canUpdate={canUpdate} />
    </AppShell>
  );
}
