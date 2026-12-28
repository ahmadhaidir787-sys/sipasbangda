import { requirePageSession } from "@/lib/rbac";
import { AppShell } from "@/components/AppShell";
import VerifikasiClient from "./VerifikasiClient";

export default async function VerifikasiPage() {
  const user = await requirePageSession([
    "SUPER_ADMIN",
    "ADMIN_PERSURATAN",
    "VERIFIKATOR",
  ]);
  return (
    <AppShell user={user} title="Verifikasi Surat Masuk">
      <VerifikasiClient />
    </AppShell>
  );
}
