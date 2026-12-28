import { requirePageSession } from "@/lib/rbac";
import { AppShell } from "@/components/AppShell";
import MasterUnitsClient from "./MasterUnitsClient";

export default async function MasterUnitsPage() {
  const user = await requirePageSession(["SUPER_ADMIN"]);
  return (
    <AppShell user={user} title="Master Unit Kerja">
      <MasterUnitsClient />
    </AppShell>
  );
}
