import { requirePageSession } from "@/lib/rbac";
import { AppShell } from "@/components/AppShell";
import SuratMasukClient from "./SuratMasukClient";

export default async function SuratMasukPage() {
  const user = await requirePageSession([
    "SUPER_ADMIN",
    "ADMIN_PERSURATAN",
    "ADMIN_DISPOSISI",
    "ADMIN_MONITORING",
    "VERIFIKATOR",
    "KOORDINATOR_VIEWER",
  ]);
  const canCreate = user.roles.some((r) =>
    ["SUPER_ADMIN", "ADMIN_PERSURATAN"].includes(r)
  );
  return (
    <AppShell user={user} title="Surat Masuk">
      <SuratMasukClient canCreate={canCreate} />
    </AppShell>
  );
}
