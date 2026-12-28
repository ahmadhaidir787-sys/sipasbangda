import { prisma } from "../src/lib/prisma";
import { syncSrikandiModule } from "../src/lib/srikandi/scraper";

const DEFAULT_MODULES = ["verifikasi_naskah", "surat_masuk"];

async function main() {
  const downloadAttachments = process.argv.includes("--download");
  const validProfiles = await prisma.srikandi_profiles.findMany({
    where: { session_status: "VALID" },
    orderBy: { id: "asc" },
  });

  console.log(
    `[${new Date().toISOString()}] SRIKANDI CRON SYNC — ${validProfiles.length} profil VALID`
  );

  for (const prof of validProfiles) {
    for (const mod of DEFAULT_MODULES) {
      try {
        const res = await syncSrikandiModule({
          ownerUserId: Number(prof.owner_user_id),
          profileId: Number(prof.id),
          profileCode: prof.profile_code,
          moduleSource: mod,
          maxPages: 1,
          fetchDetails: true,
          downloadAttachments,
        });
        console.log(
          ` - user=${prof.owner_user_id} profile=${prof.profile_code} mod=${mod}: ${res.status} (fetched=${res.totalFetched}, new=${res.newItems}, upd=${res.updatedItems})`
        );
        if (res.status === "FAILED") break;
      } catch (err) {
        console.error(
          ` - user=${prof.owner_user_id} profile=${prof.profile_code} mod=${mod} ERROR:`,
          err instanceof Error ? err.message : err
        );
      }
    }
  }
}

main()
  .catch((err) => {
    console.error("Srikandi cron sync gagal:", err);
    process.exit(1);
  })
  .finally(async () => {
    await prisma.$disconnect();
  });
