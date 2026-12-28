import { prisma } from "../src/lib/prisma";
import {
  checkSrikandiSession,
  seedInteractiveSrikandiSession,
  syncSrikandiModule,
} from "../src/lib/srikandi/scraper";

function getArg(flag: string): string | undefined {
  const idx = process.argv.indexOf(flag);
  return idx >= 0 ? process.argv[idx + 1] : undefined;
}

function hasFlag(flag: string): boolean {
  return process.argv.includes(flag);
}

async function main() {
  const userIdStr = getArg("--user-id");
  const profileCode = getArg("--profile") || "default";
  const moduleSource = getArg("--module") || "verifikasi_naskah";
  const maxPages = Number(getArg("--pages") || "1");

  if (!userIdStr || !/^\d+$/.test(userIdStr)) {
    console.error(
      "Penggunaan: npx tsx scripts/srikandi-scrape.ts --user-id <id> [--profile default] [--check-session | --interactive-seed | --module verifikasi_naskah --pages 1 --download]"
    );
    process.exit(1);
  }

  const ownerUserId = Number(userIdStr);
  const profile = await prisma.srikandi_profiles.findUnique({
    where: {
      owner_user_id_profile_code: {
        owner_user_id: BigInt(ownerUserId),
        profile_code: profileCode,
      },
    },
  });

  if (!profile) {
    console.error(
      `Profil SRIKANDI '${profileCode}' untuk user_id=${ownerUserId} belum terdaftar.`
    );
    process.exit(1);
  }

  if (hasFlag("--check-session")) {
    const res = await checkSrikandiSession(ownerUserId, profileCode);
    console.log(JSON.stringify(res, null, 2));
    return;
  }

  if (hasFlag("--interactive-seed")) {
    const res = await seedInteractiveSrikandiSession(ownerUserId, profileCode);
    console.log(JSON.stringify(res, null, 2));
    return;
  }

  const res = await syncSrikandiModule({
    ownerUserId,
    profileId: Number(profile.id),
    profileCode,
    moduleSource,
    maxPages: Number.isFinite(maxPages) && maxPages > 0 ? maxPages : 1,
    fetchDetails: !hasFlag("--no-details"),
    downloadAttachments: hasFlag("--download"),
  });
  console.log(JSON.stringify(res, null, 2));
}

main()
  .catch((err) => {
    console.error("Srikandi CLI gagal:", err);
    process.exit(1);
  })
  .finally(async () => {
    await prisma.$disconnect();
  });
