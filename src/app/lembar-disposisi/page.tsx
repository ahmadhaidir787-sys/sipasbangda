import { requirePageSession } from "@/lib/rbac";
import { AppShell } from "@/components/AppShell";
import DisposisiClient from "./DisposisiClient";

export default async function LembarDisposisiPage({
  searchParams,
}: {
  searchParams: Promise<{ suratId?: string }>;
}) {
  const user = await requirePageSession([
    "SUPER_ADMIN",
    "ADMIN_PERSURATAN",
    "ADMIN_DISPOSISI",
  ]);
  const params = await searchParams;
  const initialSuratId = params.suratId ? Number(params.suratId) : undefined;
  return (
    <AppShell user={user} title="Lembar Disposisi">
      <DisposisiClient initialSuratId={initialSuratId} />
    </AppShell>
  );
}
