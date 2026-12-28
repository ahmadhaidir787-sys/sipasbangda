"use client";

import React, { useState } from "react";
import Link from "next/link";
import { usePathname, useRouter } from "next/navigation";
import {
  LayoutDashboard,
  Mail,
  Send,
  GitBranch,
  Activity,
  Archive,
  FileBarChart2,
  Bell,
  Building2,
  Users,
  ShieldCheck,
  DatabaseBackup,
  LogOut,
  Search,
  CheckCircle2,
  CloudDownload,
  Menu,
  X,
} from "lucide-react";

export interface ShellUser {
  id: number;
  unitId: number;
  name: string;
  username: string;
  roles: string[];
}

interface NavItem {
  href: string;
  label: string;
  icon: React.ComponentType<{ className?: string }>;
  roles?: string[];
}

const NAV_ITEMS: NavItem[] = [
  { href: "/", label: "Dashboard", icon: LayoutDashboard },
  {
    href: "/surat-masuk",
    label: "Surat Masuk",
    icon: Mail,
    roles: ["SUPER_ADMIN", "ADMIN_PERSURATAN", "ADMIN_DISPOSISI", "ADMIN_MONITORING", "VERIFIKATOR", "KOORDINATOR_VIEWER"],
  },
  {
    href: "/surat-keluar",
    label: "Surat Keluar",
    icon: Send,
    roles: ["SUPER_ADMIN", "ADMIN_PERSURATAN", "VERIFIKATOR", "KOORDINATOR_VIEWER", "OPERATOR_UNIT"],
  },
  {
    href: "/lembar-disposisi",
    label: "Disposisi",
    icon: GitBranch,
    roles: ["SUPER_ADMIN", "ADMIN_PERSURATAN", "ADMIN_DISPOSISI"],
  },
  {
    href: "/monitoring",
    label: "Monitoring",
    icon: Activity,
    roles: ["SUPER_ADMIN", "ADMIN_PERSURATAN", "ADMIN_MONITORING", "VERIFIKATOR"],
  },
  {
    href: "/verifikasi",
    label: "Verifikasi",
    icon: CheckCircle2,
    roles: ["SUPER_ADMIN", "ADMIN_PERSURATAN", "VERIFIKATOR"],
  },
  { href: "/tracking", label: "Tracking Surat", icon: Search },
  { href: "/srikandi", label: "Backup SRIKANDI", icon: CloudDownload },
  {
    href: "/arsip",
    label: "Arsip Digital",
    icon: Archive,
    roles: ["SUPER_ADMIN", "ADMIN_PERSURATAN", "VERIFIKATOR", "OPERATOR_UNIT"],
  },
  {
    href: "/laporan",
    label: "Laporan",
    icon: FileBarChart2,
    roles: ["SUPER_ADMIN", "ADMIN_PERSURATAN", "VERIFIKATOR", "KOORDINATOR_VIEWER"],
  },
  { href: "/notifikasi", label: "Notifikasi", icon: Bell },
  {
    href: "/master-units",
    label: "Master Unit",
    icon: Building2,
    roles: ["SUPER_ADMIN"],
  },
  {
    href: "/users",
    label: "Pengguna",
    icon: Users,
    roles: ["SUPER_ADMIN"],
  },
  {
    href: "/audit",
    label: "Log Aktivitas",
    icon: ShieldCheck,
    roles: ["SUPER_ADMIN", "VERIFIKATOR"],
  },
  {
    href: "/backup",
    label: "Backup DB",
    icon: DatabaseBackup,
    roles: ["SUPER_ADMIN"],
  },
];

export function AppShell({
  user,
  title,
  children,
}: {
  user: ShellUser;
  title: string;
  children: React.ReactNode;
}) {
  const pathname = usePathname();
  const router = useRouter();
  const [sidebarOpen, setSidebarOpen] = useState(false);

  const visibleNav = NAV_ITEMS.filter(
    (item) =>
      !item.roles || item.roles.some((r) => user.roles.includes(r))
  );

  async function handleLogout() {
    await fetch("/api/auth/logout", { method: "POST" });
    router.push("/login");
    router.refresh();
  }

  return (
    <div className="min-h-screen flex bg-slate-50 text-slate-900">
      {/* Sidebar */}
      <aside
        className={`no-print fixed inset-y-0 left-0 z-40 w-64 bg-slate-900 text-slate-100 flex flex-col transition-transform lg:static lg:translate-x-0 ${
          sidebarOpen ? "translate-x-0" : "-translate-x-full"
        }`}
      >
        <div className="px-5 py-4 border-b border-slate-800 flex items-center justify-between">
          <div className="flex items-center gap-3">
            <img
              src="/assets/logo_kemendagri.png"
              alt="Kemendagri"
              className="h-9 w-9 object-contain rounded bg-white p-0.5"
            />
            <div>
              <div className="font-bold tracking-tight text-sm text-white">
                SIPAS-BANGDA
              </div>
              <div className="text-[11px] text-slate-400">
                Ditjen Bina Bangda
              </div>
            </div>
          </div>
          <button
            type="button"
            onClick={() => setSidebarOpen(false)}
            className="lg:hidden text-slate-400 hover:text-white"
            aria-label="Tutup menu"
          >
            <X className="h-5 w-5" />
          </button>
        </div>

        <nav className="flex-1 overflow-y-auto px-3 py-4 space-y-1">
          {visibleNav.map((item) => {
            const active =
              item.href === "/"
                ? pathname === "/"
                : pathname.startsWith(item.href);
            const Icon = item.icon;
            return (
              <Link
                key={item.href}
                href={item.href}
                onClick={() => setSidebarOpen(false)}
                className={`flex items-center gap-3 px-3 py-2 rounded-lg text-sm font-medium transition-colors ${
                  active
                    ? "bg-blue-600 text-white"
                    : "text-slate-300 hover:bg-slate-800 hover:text-white"
                }`}
              >
                <Icon className="h-4 w-4 shrink-0" />
                <span>{item.label}</span>
              </Link>
            );
          })}
        </nav>

        <div className="p-4 border-t border-slate-800 text-xs">
          <div className="font-medium text-white truncate">{user.name}</div>
          <div className="text-slate-400 truncate">
            {user.roles.join(", ") || "USER"}
          </div>
          <button
            type="button"
            onClick={handleLogout}
            className="mt-3 w-full flex items-center justify-center gap-2 px-3 py-2 rounded-lg bg-slate-800 hover:bg-red-600 text-slate-200 hover:text-white transition-colors"
          >
            <LogOut className="h-4 w-4" />
            <span>Keluar</span>
          </button>
        </div>
      </aside>

      {/* Main Content */}
      <div className="flex-1 flex flex-col min-w-0">
        <header className="no-print bg-white border-b border-slate-200 px-6 py-3.5 flex items-center justify-between">
          <div className="flex items-center gap-3">
            <button
              type="button"
              onClick={() => setSidebarOpen(true)}
              className="lg:hidden p-1.5 rounded-md border border-slate-200 text-slate-700"
              aria-label="Buka menu"
            >
              <Menu className="h-5 w-5" />
            </button>
            <h1 className="text-lg font-semibold text-slate-900">{title}</h1>
          </div>
          <div className="text-xs text-slate-500 hidden sm:block">
            Login sebagai <span className="font-semibold text-slate-700">{user.username}</span>
          </div>
        </header>

        <main className="flex-1 p-6 max-w-7xl w-full mx-auto">{children}</main>
      </div>
    </div>
  );
}
