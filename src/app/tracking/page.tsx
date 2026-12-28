import { requirePageSession } from "@/lib/rbac";
import { AppShell } from "@/components/AppShell";
import TrackingClient from "./TrackingClient";

export default async function TrackingPage() {
  const user = await requirePageSession();
  return (
    <AppShell user={user} title="Tracking Surat">
      <TrackingClient />
    </AppShell>
  );
}
