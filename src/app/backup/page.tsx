import fs from "fs/promises";
import path from "path";
import { requirePageSession } from "@/lib/rbac";
import { AppShell } from "@/components/AppShell";

export default async function BackupPage() {
  const user = await requirePageSession(["SUPER_ADMIN"]);
  const backupsDir = path.resolve(process.cwd(), "storage", "backups");
  let files: { name: string; size: number; mtime: string }[] = [];

  try {
    const entries = await fs.readdir(backupsDir);
    for (const name of entries) {
      if (!name.endsWith(".json") && !name.endsWith(".sql")) continue;
      const st = await fs.stat(path.join(backupsDir, name));
      if (st.isFile()) {
        files.push({
          name,
          size: st.size,
          mtime: st.mtime.toISOString(),
        });
      }
    }
    files.sort((a, b) => b.mtime.localeCompare(a.mtime));
  } catch {
    // Belum ada folder backups
  }

  return (
    <AppShell user={user} title="Backup Database">
      <div className="space-y-4">
        <div className="bg-white rounded-xl border border-slate-200 p-5 text-sm text-slate-700">
          Jalankan pencadangan berkala melalui CLI:
          <pre className="mt-2 p-3 bg-slate-900 text-slate-100 rounded-lg text-xs overflow-x-auto">
            npx tsx scripts/cron-backup.ts
          </pre>
        </div>

        <div className="bg-white rounded-xl border border-slate-200 overflow-hidden">
          <table className="w-full text-sm text-left">
            <thead className="bg-slate-50 text-slate-600 text-xs uppercase">
              <tr>
                <th className="px-4 py-3">Nama Berkas</th>
                <th className="px-4 py-3">Ukuran</th>
                <th className="px-4 py-3">Waktu</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100">
              {files.length === 0 ? (
                <tr>
                  <td colSpan={3} className="px-4 py-8 text-center text-slate-500">
                    Belum ada berkas backup.
                  </td>
                </tr>
              ) : (
                files.map((f) => (
                  <tr key={f.name}>
                    <td className="px-4 py-3 font-mono text-xs">{f.name}</td>
                    <td className="px-4 py-3 text-xs">{Math.round(f.size / 1024)} KB</td>
                    <td className="px-4 py-3 text-xs">{f.mtime}</td>
                  </tr>
                ))
              )}
            </tbody>
          </table>
        </div>
      </div>
    </AppShell>
  );
}
