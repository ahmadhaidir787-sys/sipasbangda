import Link from "next/link";
import { requirePageSession, isOperatorUnit } from "@/lib/rbac";
import { prisma } from "@/lib/prisma";
import { AppShell } from "@/components/AppShell";

export default async function DashboardPage() {
  const user = await requirePageSession();
  const opOnly = isOperatorUnit(user);

  const [
    totalSuratMasuk,
    totalSuratKeluar,
    pendingVerifikasi,
    disposisiAktif,
    unreadNotif,
  ] = await Promise.all([
    opOnly ? Promise.resolve(0) : prisma.surat_masuk.count(),
    prisma.surat_keluar.count({
      where: opOnly ? { unit_pengolah_id: BigInt(user.unitId) } : undefined,
    }),
    opOnly
      ? Promise.resolve(0)
      : prisma.surat_masuk.count({ where: { status: "DITERIMA" } }),
    opOnly
      ? Promise.resolve(0)
      : prisma.disposisi_tujuan.count({
          where: { status: { in: ["DIDISTRIBUSIKAN", "DITERIMA_UNIT", "DIPROSES"] } },
        }),
    prisma.notifications.count({
      where: { user_id: BigInt(user.id), read_at: null },
    }),
  ]);

  const cards = [
    { label: "Total Surat Masuk", value: totalSuratMasuk, href: "/surat-masuk" },
    { label: "Total Surat Keluar", value: totalSuratKeluar, href: "/surat-keluar" },
    { label: "Menunggu Verifikasi", value: pendingVerifikasi, href: "/verifikasi" },
    { label: "Disposisi Aktif", value: disposisiAktif, href: "/monitoring" },
    { label: "Notifikasi Belum Dibaca", value: unreadNotif, href: "/notifikasi" },
  ];

  return (
    <AppShell user={user} title="Dashboard SIPAS-BANGDA">
      <div className="space-y-6">
        <div className="bg-white rounded-xl border border-slate-200 p-6 flex flex-col sm:flex-row sm:items-center justify-between gap-4">
          <div>
            <h2 className="text-lg font-bold text-slate-900">
              Selamat datang, {user.name}
            </h2>
            <p className="text-sm text-slate-600 mt-1">
              Sistem Informasi Pengelolaan Administrasi Surat — Ditjen Bina Pembangunan Daerah
            </p>
          </div>
          <Link
            href="/tracking"
            className="px-4 py-2 bg-blue-700 hover:bg-blue-800 text-white rounded-lg text-sm font-medium text-center"
          >
            Lacak Surat
          </Link>
        </div>

        <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-4">
          {cards.map((c) => (
            <Link
              key={c.label}
              href={c.href}
              className="bg-white rounded-xl border border-slate-200 p-5 hover:border-blue-400 transition-colors"
            >
              <div className="text-xs font-medium text-slate-500">{c.label}</div>
              <div className="text-2xl font-bold text-slate-900 mt-2">
                {c.value}
              </div>
            </Link>
          ))}
        </div>
      </div>
    </AppShell>
  );
}
