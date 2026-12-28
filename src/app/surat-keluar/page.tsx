import { requirePageSession } from "@/lib/rbac";
import { AppShell } from "@/components/AppShell";
import SuratKeluarClient from "./SuratKeluarClient";

export default async function SuratKeluarPage() {
  const user = await requirePageSession([
    "SUPER_ADMIN",
    "ADMIN_PERSURATAN",
    "VERIFIKATOR",
    "KOORDINATOR_VIEWER",
    "OPERATOR_UNIT",
  ]);
  const canCreate = user.roles.some((r) =>
    ["SUPER_ADMIN", "ADMIN_PERSURATAN", "OPERATOR_UNIT"].includes(r)
  );
  return (
    <AppShell user={user} title="Surat Keluar & Internal">
      <SuratKeluarClient canCreate={canCreate} />
    </AppShell>
  );
}
