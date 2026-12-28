import { prisma } from "../src/lib/prisma";

async function main() {
  const now = new Date();
  const threeDaysLater = new Date(now.getTime() + 3 * 24 * 60 * 60 * 1000);

  const [overdueCount, dueSoonCount, pendingVerifCount] = await Promise.all([
    prisma.disposisi_tujuan.count({
      where: {
        batas_waktu: { lt: now },
        status: { notIn: ["SELESAI"] },
      },
    }),
    prisma.disposisi_tujuan.count({
      where: {
        batas_waktu: { gte: now, lte: threeDaysLater },
        status: { notIn: ["SELESAI"] },
      },
    }),
    prisma.surat_masuk.count({
      where: { status: "DITERIMA" },
    }),
  ]);

  console.log(
    `[${now.toISOString()}] SIPAS-BANGDA CRON REMINDERS\n` +
      ` - Disposisi Overdue          : ${overdueCount}\n` +
      ` - Disposisi Mendekati Tenggat: ${dueSoonCount}\n` +
      ` - Surat Menunggu Verifikasi  : ${pendingVerifCount}`
  );
}

main()
  .catch((err) => {
    console.error("Cron reminders gagal:", err);
    process.exit(1);
  })
  .finally(async () => {
    await prisma.$disconnect();
  });
