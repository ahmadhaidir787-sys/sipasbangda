import { requirePageSession } from "@/lib/rbac";
import { AppShell } from "@/components/AppShell";
import UsersClient from "./UsersClient";

export default async function UsersPage() {
  const user = await requirePageSession(["SUPER_ADMIN"]);
  return (
    <AppShell user={user} title="Pengaturan Pengguna">
      <UsersClient currentUserId={user.id} />
    </AppShell>
  );
}
