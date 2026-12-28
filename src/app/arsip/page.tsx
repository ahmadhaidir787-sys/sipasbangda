import { requirePageSession } from "@/lib/rbac";
import { AppShell } from "@/components/AppShell";
import ArsipClient from "./ArsipClient";

export default async function ArsipPage() {
  const user = await requirePageSession([
    "SUPER_ADMIN",
    "ADMIN_PERSURATAN",
    "VERIFIKATOR",
    "OPERATOR_UNIT",
  ]);
  return (
    <AppShell user={user} title="Arsip Digital PDF">
      <ArsipClient />
    </AppShell>
  );
}
