import { hasRole, requirePageSession } from "@/lib/rbac";
import { AppShell } from "@/components/AppShell";
import SrikandiClient from "./SrikandiClient";

export default async function SrikandiPage() {
  const user = await requirePageSession();
  const isSuperAdmin = hasRole(user, "SUPER_ADMIN");

  return (
    <AppShell user={user} title="Backup SRIKANDI">
      <SrikandiClient userId={user.id} isSuperAdmin={isSuperAdmin} />
    </AppShell>
  );
}
