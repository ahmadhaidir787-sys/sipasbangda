"use client";

import React, { useCallback, useEffect, useState } from "react";
import {
  CheckCircle2,
  Clock,
  CloudDownload,
  Download,
  ExternalLink,
  FileText,
  FolderSync,
  KeyRound,
  Plus,
  RefreshCw,
  Search,
  ShieldAlert,
  UserCheck,
  X,
} from "lucide-react";

interface SrikandiProfile {
  id: number;
  profileCode: string;
  label: string;
  unitKerja: string | null;
  sessionStatus: string;
  lastCheckedAt: string | null;
  lastSyncAt: string | null;
  documentCount: number;
}

interface AdminProfileOverview extends SrikandiProfile {
  ownerUserId: number;
  ownerName: string;
  ownerUsername: string;
}

interface SrikandiDocumentRow {
  id: number;
  profileId: number;
  profileCode: string;
  profileLabel: string;
  moduleSource: string;
  nomorNaskah: string;
  tanggalNaskahRaw: string | null;
  tanggalSurat: string | null;
  pengirim: string | null;
  penerima: string | null;
  perihal: string;
  sifatNaskah: string | null;
  statusSrikandi: string | null;
  detailUrl: string | null;
  attachmentCount: number;
  hasExtractedText?: boolean;
  scrapedAt: string;
  updatedAt: string;
}

interface SrikandiDocumentDetail extends SrikandiDocumentRow {
  isiRingkas: string | null;
  verifikatorJson: unknown;
  penandatanganJson: unknown;
  linimasaJson: unknown;
  attachments: Array<{
    id: number;
    filename: string;
    fileType: string;
    sizeBytes: number;
    isValidPdf: boolean;
    downloadedAt: string;
  }>;
}

interface SrikandiSyncRun {
  id: number;
  ownerName: string;
  ownerUsername: string;
  profileCode: string;
  profileLabel: string;
  moduleSource: string;
  status: string;
  totalFetched: number;
  newItems: number;
  updatedItems: number;
  errorMessage: string | null;
  startedAt: string;
  finishedAt: string | null;
}

const MODULE_LABELS: Record<string, string> = {
  verifikasi_naskah: "Verifikasi Naskah",
  surat_masuk: "Surat Masuk",
  surat_keluar: "Surat Keluar",
  disposisi: "Disposisi",
};

export default function SrikandiClient({
  userId,
  isSuperAdmin,
}: {
  userId: number;
  isSuperAdmin: boolean;
}) {
  const [activeTab, setActiveTab] = useState<"documents" | "runs" | "admin">(
    "documents"
  );
  const [profiles, setProfiles] = useState<SrikandiProfile[]>([]);
  const [adminOverview, setAdminOverview] = useState<AdminProfileOverview[]>(
    []
  );
  const [documents, setDocuments] = useState<SrikandiDocumentRow[]>([]);
  const [summaryByModule, setSummaryByModule] = useState<
    Array<{ moduleSource: string; count: number }>
  >([]);
  const [analytics, setAnalytics] = useState<{
    totalDocuments: number;
    totalExtractedText: number;
    byStatus: Array<{ status: string; count: number }>;
  } | null>(null);
  const [runs, setRuns] = useState<SrikandiSyncRun[]>([]);
  const [loading, setLoading] = useState(true);
  const [busyMsg, setBusyMsg] = useState<string | null>(null);
  const [feedback, setFeedback] = useState<{
    type: "ok" | "err";
    text: string;
  } | null>(null);

  // Filter & Search
  const [q, setQ] = useState("");
  const [moduleFilter, setModuleFilter] = useState("");
  const [selectedProfileId, setSelectedProfileId] = useState<string>("");

  // Modal tambah profil
  const [showAddProfile, setShowAddProfile] = useState(false);
  const [newCode, setNewCode] = useState("default");
  const [newLabel, setNewLabel] = useState("");
  const [newUnit, setNewUnit] = useState("");

  // Modal detail dokumen
  const [detailDoc, setDetailDoc] = useState<SrikandiDocumentDetail | null>(
    null
  );

  // Modal Login & OTP SRIKANDI
  const [loginModalProfile, setLoginModalProfile] =
    useState<SrikandiProfile | null>(null);
  const [loginStage, setLoginStage] = useState<
    "INIT" | "CREDENTIALS" | "OTP"
  >("INIT");
  const [loginSessionId, setLoginSessionId] = useState<string | null>(null);
  const [captchaDataUrl, setCaptchaDataUrl] = useState<string | null>(null);
  const [srikandiUsername, setSrikandiUsername] = useState("");
  const [srikandiPassword, setSrikandiPassword] = useState("");
  const [srikandiCaptcha, setSrikandiCaptcha] = useState("");
  const [srikandiOtp, setSrikandiOtp] = useState("");
  const [rememberDevice, setRememberDevice] = useState(true);
  const [loginBusy, setLoginBusy] = useState(false);
  const [loginError, setLoginError] = useState<string | null>(null);

  // Opsi sync
  const [syncModule, setSyncModule] = useState("verifikasi_naskah");
  const [syncPages, setSyncPages] = useState(1);
  const [syncFetchDetails, setSyncFetchDetails] = useState(true);
  const [syncDownload, setSyncDownload] = useState(false);

  const loadAll = useCallback(async () => {
    setLoading(true);
    try {
      const params = new URLSearchParams();
      if (q.trim()) params.set("q", q.trim());
      if (moduleFilter) params.set("moduleSource", moduleFilter);
      if (selectedProfileId) params.set("profileId", selectedProfileId);

      const [profRes, docRes, runRes] = await Promise.all([
        fetch("/api/srikandi/profiles"),
        fetch(`/api/srikandi/documents?${params.toString()}`),
        fetch(
          `/api/srikandi/sync${isSuperAdmin && activeTab === "admin" ? "?scope=all" : ""}`
        ),
      ]);

      if (profRes.ok) {
        const pData = await profRes.json();
        setProfiles(pData.profiles ?? []);
        setAdminOverview(pData.adminOverview ?? []);
      }
      if (docRes.ok) {
        const dData = await docRes.json();
        setDocuments(dData.items ?? []);
        setSummaryByModule(dData.summaryByModule ?? []);
        setAnalytics(dData.analytics ?? null);
      }
      if (runRes.ok) {
        const rData = await runRes.json();
        setRuns(rData.runs ?? []);
      }
    } finally {
      setLoading(false);
    }
  }, [q, moduleFilter, selectedProfileId, isSuperAdmin, activeTab]);

  useEffect(() => {
    loadAll();
  }, [loadAll]);

  async function handleCreateProfile(e: React.FormEvent) {
    e.preventDefault();
    setFeedback(null);
    setBusyMsg("Menyimpan profil SRIKANDI...");
    try {
      const res = await fetch("/api/srikandi/profiles", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({
          profileCode: newCode,
          label: newLabel,
          unitKerja: newUnit || null,
        }),
      });
      const data = await res.json();
      if (!res.ok) {
        setFeedback({ type: "err", text: data.error || "Gagal menyimpan profil." });
      } else {
        setFeedback({
          type: "ok",
          text: `Profil '${data.profileCode}' berhasil disimpan.`,
        });
        setShowAddProfile(false);
        setNewLabel("");
        setNewUnit("");
        await loadAll();
      }
    } finally {
      setBusyMsg(null);
    }
  }

  async function handleSyncAction(
    profileId: number,
    action: "check_session" | "sync"
  ) {
    setFeedback(null);
    setBusyMsg(
      action === "check_session"
        ? "Memeriksa validitas sesi SRIKANDI..."
        : `Menjalankan sinkronisasi ${MODULE_LABELS[syncModule] ?? syncModule}...`
    );
    try {
      const res = await fetch("/api/srikandi/sync", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({
          profileId,
          action,
          moduleSource: syncModule,
          maxPages: syncPages,
          fetchDetails: syncFetchDetails,
          downloadAttachments: syncDownload,
        }),
      });
      const data = await res.json();
      if (!res.ok) {
        setFeedback({ type: "err", text: data.error || "Operasi gagal." });
      } else if (action === "check_session") {
        setFeedback({
          type: data.result?.valid ? "ok" : "err",
          text: data.result?.reason || "Pemeriksaan sesi selesai.",
        });
      } else {
        const r = data.result;
        setFeedback({
          type: r?.status === "SUCCESS" ? "ok" : "err",
          text:
            r?.status === "SUCCESS"
              ? `Sync selesai: ${r.totalFetched} data (${r.newItems} baru, ${r.updatedItems} diperbarui).`
              : `Sync gagal: ${r?.errorMessage || "Kesalahan tidak diketahui."}`,
        });
      }
      await loadAll();
    } finally {
      setBusyMsg(null);
    }
  }

  async function openDetail(id: number) {
    const res = await fetch(`/api/srikandi/documents/${id}`);
    if (res.ok) {
      setDetailDoc(await res.json());
    }
  }

  async function openLoginModal(profile: SrikandiProfile) {
    setLoginModalProfile(profile);
    setLoginStage("INIT");
    setLoginSessionId(null);
    setCaptchaDataUrl(null);
    setSrikandiPassword("");
    setSrikandiCaptcha("");
    setSrikandiOtp("");
    setLoginError(null);
    setLoginBusy(true);

    try {
      const res = await fetch("/api/srikandi/auth", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ step: "init", profileId: profile.id }),
      });
      const data = await res.json();
      if (!res.ok) {
        setLoginError(data.error || "Gagal membuka halaman login SRIKANDI.");
        setLoginStage("CREDENTIALS");
      } else {
        setLoginSessionId(data.loginSessionId);
        setCaptchaDataUrl(data.captchaDataUrl ?? null);
        setLoginStage("CREDENTIALS");
      }
    } finally {
      setLoginBusy(false);
    }
  }

  async function closeLoginModal() {
    if (loginSessionId) {
      void fetch("/api/srikandi/auth", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ step: "cancel", loginSessionId }),
      });
    }
    setLoginModalProfile(null);
    setLoginSessionId(null);
    setSrikandiPassword("");
  }

  async function handleSubmitCredentials(e: React.FormEvent) {
    e.preventDefault();
    if (!loginSessionId) return;
    setLoginError(null);
    setLoginBusy(true);
    try {
      const res = await fetch("/api/srikandi/auth", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({
          step: "credentials",
          loginSessionId,
          username: srikandiUsername,
          password: srikandiPassword,
          captchaText: srikandiCaptcha || undefined,
        }),
      });
      const data = await res.json();
      if (!res.ok) {
        setLoginError(data.error || "Gagal mengirim kredensial.");
        return;
      }
      if (data.status === "OTP_REQUIRED") {
        setLoginStage("OTP");
        return;
      }
      if (data.status === "RETRY") {
        setLoginError(data.message);
        setCaptchaDataUrl(data.captchaDataUrl ?? null);
        setSrikandiCaptcha("");
        return;
      }
      if (data.status === "SUCCESS") {
        setFeedback({ type: "ok", text: data.message });
        setLoginModalProfile(null);
        setLoginSessionId(null);
        setSrikandiPassword("");
        await loadAll();
      }
    } finally {
      setLoginBusy(false);
    }
  }

  async function handleSubmitOtp(e: React.FormEvent) {
    e.preventDefault();
    if (!loginSessionId) return;
    setLoginError(null);
    setLoginBusy(true);
    try {
      const res = await fetch("/api/srikandi/auth", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({
          step: "otp",
          loginSessionId,
          otpCode: srikandiOtp,
          rememberDevice,
        }),
      });
      const data = await res.json();
      if (!res.ok) {
        setLoginError(data.error || "Gagal memverifikasi OTP.");
        return;
      }
      if (data.status === "OTP_INVALID") {
        setLoginError(data.message);
        return;
      }
      if (data.status === "SUCCESS") {
        setFeedback({ type: "ok", text: data.message });
        setLoginModalProfile(null);
        setLoginSessionId(null);
        setSrikandiPassword("");
        await loadAll();
      }
    } finally {
      setLoginBusy(false);
    }
  }

  return (
    <div className="space-y-6">
      {/* Header & Penjelasan Submodul Mandiri */}
      <div className="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
        <div className="flex flex-col gap-4 md:flex-row md:items-center md:justify-between">
          <div>
            <h2 className="text-lg font-semibold text-slate-900">
              Brankas Backup & Progres SRIKANDI (Mandiri Per-Pengguna)
            </h2>
            <p className="mt-1 text-sm text-slate-600">
              Menyimpan salinan data naskah & lampiran dari akun SRIKANDI Anda
              secara privat untuk pencarian cepat dan pemantauan status terkini.
            </p>
          </div>
          <button
            type="button"
            onClick={() => setShowAddProfile(true)}
            className="inline-flex items-center gap-2 rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800"
          >
            <Plus className="h-4 w-4" />
            Tambah Profil SRIKANDI
          </button>
        </div>

        {/* Profil Saya */}
        <div className="mt-4 grid gap-3 md:grid-cols-2 lg:grid-cols-3">
          {profiles.length === 0 ? (
            <div className="col-span-full rounded-lg border border-dashed border-slate-300 bg-slate-50 p-4 text-sm text-slate-600">
              Anda belum mendaftarkan profil akun SRIKANDI. Klik{" "}
              <strong>Tambah Profil SRIKANDI</strong> untuk memulai.
            </div>
          ) : (
            profiles.map((p) => (
              <div
                key={p.id}
                className="flex flex-col justify-between rounded-lg border border-slate-200 bg-slate-50 p-4"
              >
                <div>
                  <div className="flex items-center justify-between gap-2">
                    <span className="font-semibold text-slate-900">
                      {p.label}
                    </span>
                    <span
                      className={`inline-flex items-center gap-1 rounded-full px-2.5 py-0.5 text-xs font-medium ${
                        p.sessionStatus === "VALID"
                          ? "bg-emerald-100 text-emerald-800"
                          : p.sessionStatus === "EXPIRED"
                            ? "bg-rose-100 text-rose-800"
                            : "bg-amber-100 text-amber-800"
                      }`}
                    >
                      {p.sessionStatus === "VALID" ? (
                        <CheckCircle2 className="h-3 w-3" />
                      ) : (
                        <ShieldAlert className="h-3 w-3" />
                      )}
                      {p.sessionStatus}
                    </span>
                  </div>
                  <p className="mt-1 text-xs text-slate-500">
                    Kode: <code>{p.profileCode}</code> • {p.documentCount} dokumen
                  </p>
                  {p.lastSyncAt && (
                    <p className="mt-0.5 text-xs text-slate-500">
                      Sync terakhir:{" "}
                      {new Date(p.lastSyncAt).toLocaleString("id-ID")}
                    </p>
                  )}
                </div>

                <div className="mt-3 flex flex-wrap gap-2">
                  <button
                    type="button"
                    disabled={!!busyMsg}
                    onClick={() => openLoginModal(p)}
                    className="inline-flex items-center gap-1 rounded bg-slate-900 px-2.5 py-1 text-xs font-medium text-white hover:bg-slate-800 disabled:opacity-50"
                  >
                    <KeyRound className="h-3.5 w-3.5" />
                    Login / Perbarui Sesi
                  </button>
                  <button
                    type="button"
                    disabled={!!busyMsg}
                    onClick={() => handleSyncAction(p.id, "check_session")}
                    className="inline-flex items-center gap-1 rounded border border-slate-300 bg-white px-2.5 py-1 text-xs font-medium text-slate-700 hover:bg-slate-100 disabled:opacity-50"
                  >
                    <UserCheck className="h-3.5 w-3.5" />
                    Cek Sesi
                  </button>
                  <button
                    type="button"
                    disabled={!!busyMsg}
                    onClick={() => handleSyncAction(p.id, "sync")}
                    className="inline-flex items-center gap-1 rounded bg-blue-600 px-2.5 py-1 text-xs font-medium text-white hover:bg-blue-700 disabled:opacity-50"
                  >
                    <FolderSync className="h-3.5 w-3.5" />
                    Sinkronkan
                  </button>
                </div>

                {p.sessionStatus !== "VALID" && (
                  <p className="mt-2 text-[11px] text-amber-700">
                    Sesi belum aktif. Klik <strong>Login / Perbarui Sesi</strong>{" "}
                    untuk masuk dengan akun SRIKANDI Anda (mendukung CAPTCHA &amp;
                    OTP).
                  </p>
                )}
              </div>
            ))
          )}
        </div>

        {/* Pengaturan Sinkronisasi */}
        {profiles.length > 0 && (
          <div className="mt-4 flex flex-wrap items-center gap-3 border-t border-slate-200 pt-3 text-xs text-slate-700">
            <span className="font-medium">Opsi Sinkronisasi:</span>
            <select
              value={syncModule}
              onChange={(e) => setSyncModule(e.target.value)}
              className="rounded border border-slate-300 bg-white px-2 py-1"
            >
              <option value="verifikasi_naskah">Verifikasi Naskah</option>
              <option value="surat_masuk">Surat Masuk</option>
              <option value="surat_keluar">Surat Keluar</option>
              <option value="disposisi">Disposisi</option>
            </select>
            <label className="inline-flex items-center gap-1">
              Halaman:
              <input
                type="number"
                min={1}
                max={5}
                value={syncPages}
                onChange={(e) => setSyncPages(Number(e.target.value) || 1)}
                className="w-14 rounded border border-slate-300 px-2 py-1"
              />
            </label>
            <label className="inline-flex items-center gap-1.5">
              <input
                type="checkbox"
                checked={syncFetchDetails}
                onChange={(e) => setSyncFetchDetails(e.target.checked)}
              />
              Ambil Detail Progres (Verifikator &amp; Linimasa)
            </label>
            <label className="inline-flex items-center gap-1.5">
              <input
                type="checkbox"
                checked={syncDownload}
                onChange={(e) => setSyncDownload(e.target.checked)}
              />
              Unduh PDF Lampiran
            </label>
          </div>
        )}

        {busyMsg && (
          <div className="mt-3 flex items-center gap-2 rounded-lg bg-blue-50 px-3 py-2 text-sm text-blue-800">
            <RefreshCw className="h-4 w-4 animate-spin" />
            {busyMsg}
          </div>
        )}
        {feedback && (
          <div
            className={`mt-3 rounded-lg px-3 py-2 text-sm ${
              feedback.type === "ok"
                ? "bg-emerald-50 text-emerald-800"
                : "bg-rose-50 text-rose-800"
            }`}
          >
            {feedback.text}
          </div>
        )}
      </div>

      {/* Tabs */}
      <div className="flex gap-2 border-b border-slate-200">
        <button
          type="button"
          onClick={() => setActiveTab("documents")}
          className={`border-b-2 px-4 py-2 text-sm font-medium ${
            activeTab === "documents"
              ? "border-slate-900 text-slate-900"
              : "border-transparent text-slate-500 hover:text-slate-800"
          }`}
        >
          Data Backup & Pencarian
        </button>
        <button
          type="button"
          onClick={() => setActiveTab("runs")}
          className={`border-b-2 px-4 py-2 text-sm font-medium ${
            activeTab === "runs"
              ? "border-slate-900 text-slate-900"
              : "border-transparent text-slate-500 hover:text-slate-800"
          }`}
        >
          Riwayat Sinkronisasi
        </button>
        {isSuperAdmin && (
          <button
            type="button"
            onClick={() => setActiveTab("admin")}
            className={`border-b-2 px-4 py-2 text-sm font-medium ${
              activeTab === "admin"
                ? "border-slate-900 text-slate-900"
                : "border-transparent text-slate-500 hover:text-slate-800"
            }`}
          >
            Monitor User (Super Admin)
          </button>
        )}
      </div>

      {/* Tab 1: Documents */}
      {activeTab === "documents" && (
        <div className="space-y-4 rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
          <div className="flex flex-col gap-3 md:flex-row md:items-center">
            <div className="relative flex-1">
              <Search className="absolute left-3 top-2.5 h-4 w-4 text-slate-400" />
              <input
                type="text"
                placeholder="Cari nomor naskah, perihal, pengirim, atau isi teks PDF..."
                value={q}
                onChange={(e) => setQ(e.target.value)}
                className="w-full rounded-lg border border-slate-300 py-2 pl-9 pr-3 text-sm"
              />
            </div>
            <select
              value={moduleFilter}
              onChange={(e) => setModuleFilter(e.target.value)}
              className="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm"
            >
              <option value="">Semua Modul</option>
              <option value="verifikasi_naskah">Verifikasi Naskah</option>
              <option value="surat_masuk">Surat Masuk</option>
              <option value="surat_keluar">Surat Keluar</option>
              <option value="disposisi">Disposisi</option>
            </select>
            {profiles.length > 1 && (
              <select
                value={selectedProfileId}
                onChange={(e) => setSelectedProfileId(e.target.value)}
                className="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm"
              >
                <option value="">Semua Profil</option>
                {profiles.map((p) => (
                  <option key={p.id} value={String(p.id)}>
                    {p.label}
                  </option>
                ))}
              </select>
            )}
            <a
              href={`/api/srikandi/export?${new URLSearchParams({
                ...(q.trim() ? { q: q.trim() } : {}),
                ...(moduleFilter ? { moduleSource: moduleFilter } : {}),
                ...(selectedProfileId ? { profileId: selectedProfileId } : {}),
              }).toString()}`}
              className="inline-flex items-center gap-1.5 rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50"
            >
              <Download className="h-4 w-4" />
              Ekspor CSV
            </a>
          </div>

          {analytics && analytics.totalDocuments > 0 && (
            <div className="flex flex-wrap items-center gap-2 rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-xs text-slate-700">
              <span className="font-semibold text-slate-900">
                Analitik: {analytics.totalDocuments} Naskah
              </span>
              <span className="text-slate-400">•</span>
              <span>{analytics.totalExtractedText} Terindeks Teks PDF</span>
              {analytics.byStatus.map((st) => (
                <span
                  key={st.status}
                  className="rounded bg-white px-2 py-0.5 text-[11px] font-medium text-slate-700 ring-1 ring-slate-200"
                >
                  {st.status}: {st.count}
                </span>
              ))}
            </div>
          )}

          {summaryByModule.length > 0 && (
            <div className="flex flex-wrap gap-2 text-xs">
              {summaryByModule.map((s) => (
                <span
                  key={s.moduleSource}
                  className="rounded-full bg-slate-100 px-3 py-1 font-medium text-slate-700"
                >
                  {MODULE_LABELS[s.moduleSource] ?? s.moduleSource}: {s.count}
                </span>
              ))}
            </div>
          )}

          <div className="overflow-x-auto">
            <table className="w-full border-collapse text-left text-sm">
              <thead>
                <tr className="border-b border-slate-200 text-xs uppercase text-slate-500">
                  <th className="py-2.5 pr-3">Nomor & Tanggal</th>
                  <th className="py-2.5 pr-3">Perihal</th>
                  <th className="py-2.5 pr-3">Pengirim / Penerima</th>
                  <th className="py-2.5 pr-3">Modul</th>
                  <th className="py-2.5 pr-3">Status Terkini</th>
                  <th className="py-2.5 text-right">Aksi</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {loading ? (
                  <tr>
                    <td colSpan={6} className="py-8 text-center text-slate-500">
                      Memuat data backup SRIKANDI...
                    </td>
                  </tr>
                ) : documents.length === 0 ? (
                  <tr>
                    <td colSpan={6} className="py-8 text-center text-slate-500">
                      Belum ada data backup SRIKANDI yang cocok.
                    </td>
                  </tr>
                ) : (
                  documents.map((d) => (
                    <tr key={d.id} className="hover:bg-slate-50">
                      <td className="py-3 pr-3 align-top">
                        <div className="font-medium text-slate-900">
                          {d.nomorNaskah}
                        </div>
                        <div className="text-xs text-slate-500">
                          {d.tanggalNaskahRaw || d.tanggalSurat || "-"}
                        </div>
                      </td>
                      <td className="max-w-md py-3 pr-3 align-top text-slate-800">
                        {d.perihal}
                        {d.attachmentCount > 0 && (
                          <span className="ml-2 inline-flex items-center gap-1 rounded bg-blue-50 px-1.5 py-0.5 text-[11px] font-medium text-blue-700">
                            <FileText className="h-3 w-3" />
                            {d.attachmentCount} PDF
                          </span>
                        )}
                        {d.hasExtractedText && (
                          <span className="ml-1 inline-flex items-center rounded bg-emerald-50 px-1.5 py-0.5 text-[11px] font-medium text-emerald-700">
                            Teks PDF
                          </span>
                        )}
                      </td>
                      <td className="max-w-xs py-3 pr-3 align-top text-xs text-slate-600">
                        <div>{d.pengirim || "-"}</div>
                        {d.penerima && (
                          <div className="mt-0.5 text-slate-400">
                            → {d.penerima}
                          </div>
                        )}
                      </td>
                      <td className="py-3 pr-3 align-top">
                        <span className="rounded bg-slate-100 px-2 py-0.5 text-xs text-slate-700">
                          {MODULE_LABELS[d.moduleSource] ?? d.moduleSource}
                        </span>
                      </td>
                      <td className="py-3 pr-3 align-top">
                        <span className="inline-flex items-center gap-1 rounded-full bg-amber-50 px-2.5 py-0.5 text-xs font-medium text-amber-800">
                          <Clock className="h-3 w-3" />
                          {d.statusSrikandi || "-"}
                        </span>
                      </td>
                      <td className="py-3 text-right align-top">
                        <button
                          type="button"
                          onClick={() => openDetail(d.id)}
                          className="rounded border border-slate-300 px-2.5 py-1 text-xs font-medium text-slate-700 hover:bg-slate-100"
                        >
                          Detail Progres
                        </button>
                      </td>
                    </tr>
                  ))
                )}
              </tbody>
            </table>
          </div>
        </div>
      )}

      {/* Tab 2: Sync Runs */}
      {activeTab === "runs" && (
        <div className="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
          <h3 className="mb-3 text-sm font-semibold text-slate-900">
            Riwayat Sinkronisasi Anda
          </h3>
          <div className="overflow-x-auto">
            <table className="w-full text-left text-sm">
              <thead>
                <tr className="border-b border-slate-200 text-xs uppercase text-slate-500">
                  <th className="py-2 pr-3">Waktu</th>
                  <th className="py-2 pr-3">Profil</th>
                  <th className="py-2 pr-3">Modul</th>
                  <th className="py-2 pr-3">Status</th>
                  <th className="py-2 pr-3">Hasil</th>
                  <th className="py-2">Keterangan</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {runs.length === 0 ? (
                  <tr>
                    <td colSpan={6} className="py-6 text-center text-slate-500">
                      Belum ada riwayat sinkronisasi.
                    </td>
                  </tr>
                ) : (
                  runs.map((r) => (
                    <tr key={r.id}>
                      <td className="py-2.5 pr-3 text-xs text-slate-600">
                        {new Date(r.startedAt).toLocaleString("id-ID")}
                      </td>
                      <td className="py-2.5 pr-3 text-xs font-medium">
                        {r.profileLabel} ({r.profileCode})
                      </td>
                      <td className="py-2.5 pr-3 text-xs">
                        {MODULE_LABELS[r.moduleSource] ?? r.moduleSource}
                      </td>
                      <td className="py-2.5 pr-3">
                        <span
                          className={`rounded-full px-2 py-0.5 text-xs font-medium ${
                            r.status === "SUCCESS"
                              ? "bg-emerald-100 text-emerald-800"
                              : r.status === "FAILED"
                                ? "bg-rose-100 text-rose-800"
                                : "bg-blue-100 text-blue-800"
                          }`}
                        >
                          {r.status}
                        </span>
                      </td>
                      <td className="py-2.5 pr-3 text-xs text-slate-700">
                        {r.totalFetched} total ({r.newItems} baru,{" "}
                        {r.updatedItems} update)
                      </td>
                      <td className="py-2.5 text-xs text-rose-600">
                        {r.errorMessage || "-"}
                      </td>
                    </tr>
                  ))
                )}
              </tbody>
            </table>
          </div>
        </div>
      )}

      {/* Tab 3: Admin Overview (Metadata-only, tanpa isi dokumen user lain) */}
      {activeTab === "admin" && isSuperAdmin && (
        <div className="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
          <h3 className="mb-1 text-sm font-semibold text-slate-900">
            Status Sinkronisasi Pengguna SRIKANDI (Metadata Only)
          </h3>
          <p className="mb-3 text-xs text-slate-500">
            Menampilkan status sesi & jumlah backup tiap pengguna tanpa membuka
            isi naskah privat pengguna lain.
          </p>
          <div className="overflow-x-auto">
            <table className="w-full text-left text-sm">
              <thead>
                <tr className="border-b border-slate-200 text-xs uppercase text-slate-500">
                  <th className="py-2 pr-3">Pengguna</th>
                  <th className="py-2 pr-3">Profil SRIKANDI</th>
                  <th className="py-2 pr-3">Status Sesi</th>
                  <th className="py-2 pr-3">Jumlah Dokumen</th>
                  <th className="py-2">Sync Terakhir</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {adminOverview.map((a) => (
                  <tr key={a.id}>
                    <td className="py-2.5 pr-3 text-xs font-medium text-slate-900">
                      {a.ownerName} ({a.ownerUsername})
                    </td>
                    <td className="py-2.5 pr-3 text-xs text-slate-700">
                      {a.label} (<code>{a.profileCode}</code>)
                    </td>
                    <td className="py-2.5 pr-3 text-xs">{a.sessionStatus}</td>
                    <td className="py-2.5 pr-3 text-xs">{a.documentCount}</td>
                    <td className="py-2.5 text-xs text-slate-500">
                      {a.lastSyncAt
                        ? new Date(a.lastSyncAt).toLocaleString("id-ID")
                        : "-"}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </div>
      )}

      {/* Modal Login & OTP SRIKANDI */}
      {loginModalProfile && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4">
          <div className="w-full max-w-md rounded-xl bg-white p-5 shadow-xl">
            <div className="flex items-center justify-between">
              <div>
                <h3 className="text-base font-semibold text-slate-900">
                  Login SRIKANDI — {loginModalProfile.label}
                </h3>
                <p className="text-xs text-slate-500">
                  Kredensial hanya dipakai untuk sesi login dan tidak disimpan
                  di database.
                </p>
              </div>
              <button
                type="button"
                onClick={closeLoginModal}
                className="text-slate-400 hover:text-slate-600"
              >
                <X className="h-5 w-5" />
              </button>
            </div>

            {loginError && (
              <div className="mt-3 rounded-lg bg-rose-50 px-3 py-2 text-xs text-rose-800">
                {loginError}
              </div>
            )}

            {loginStage === "INIT" && (
              <div className="flex items-center gap-2 py-8 text-sm text-slate-600">
                <RefreshCw className="h-4 w-4 animate-spin" />
                Membuka halaman login portal SRIKANDI...
              </div>
            )}

            {loginStage === "CREDENTIALS" && (
              <form
                onSubmit={handleSubmitCredentials}
                className="mt-4 space-y-3"
              >
                <div>
                  <label className="block text-xs font-medium text-slate-700">
                    Username / NIP SRIKANDI
                  </label>
                  <input
                    type="text"
                    required
                    value={srikandiUsername}
                    onChange={(e) => setSrikandiUsername(e.target.value)}
                    placeholder="Masukkan username atau NIP"
                    className="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                  />
                </div>
                <div>
                  <label className="block text-xs font-medium text-slate-700">
                    Kata Sandi SRIKANDI
                  </label>
                  <input
                    type="password"
                    required
                    value={srikandiPassword}
                    onChange={(e) => setSrikandiPassword(e.target.value)}
                    placeholder="Masukkan kata sandi"
                    className="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                  />
                </div>
                {captchaDataUrl && (
                  <div className="rounded-lg border border-slate-200 bg-slate-50 p-3">
                    <label className="block text-xs font-medium text-slate-700">
                      Kode CAPTCHA Portal SRIKANDI
                    </label>
                    <img
                      src={captchaDataUrl}
                      alt="CAPTCHA SRIKANDI"
                      className="my-2 h-14 rounded border border-slate-300 bg-white object-contain"
                    />
                    <input
                      type="text"
                      required
                      value={srikandiCaptcha}
                      onChange={(e) => setSrikandiCaptcha(e.target.value)}
                      placeholder="Ketik karakter pada gambar di atas"
                      className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm"
                    />
                  </div>
                )}
                <div className="flex justify-end gap-2 pt-2">
                  <button
                    type="button"
                    onClick={closeLoginModal}
                    className="rounded-lg border border-slate-300 px-4 py-2 text-sm text-slate-700"
                  >
                    Batal
                  </button>
                  <button
                    type="submit"
                    disabled={loginBusy || !loginSessionId}
                    className="rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800 disabled:opacity-50"
                  >
                    {loginBusy ? "Memproses..." : "Masuk"}
                  </button>
                </div>
              </form>
            )}

            {loginStage === "OTP" && (
              <form onSubmit={handleSubmitOtp} className="mt-4 space-y-3">
                <div className="rounded-lg bg-blue-50 p-3 text-xs text-blue-800">
                  Portal SRIKANDI meminta verifikasi 2FA. Masukkan kode OTP yang
                  Anda terima.
                </div>
                <div>
                  <label className="block text-xs font-medium text-slate-700">
                    Kode OTP
                  </label>
                  <input
                    type="text"
                    required
                    value={srikandiOtp}
                    onChange={(e) => setSrikandiOtp(e.target.value)}
                    placeholder="Masukkan kode OTP"
                    className="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm tracking-widest"
                  />
                </div>
                <label className="inline-flex items-center gap-2 text-xs text-slate-700">
                  <input
                    type="checkbox"
                    checked={rememberDevice}
                    onChange={(e) => setRememberDevice(e.target.checked)}
                  />
                  Ingat perangkat ini (jika tersedia)
                </label>
                <div className="flex justify-end gap-2 pt-2">
                  <button
                    type="button"
                    onClick={closeLoginModal}
                    className="rounded-lg border border-slate-300 px-4 py-2 text-sm text-slate-700"
                  >
                    Batal
                  </button>
                  <button
                    type="submit"
                    disabled={loginBusy}
                    className="rounded-lg bg-blue-600 px-4 py-2 text-sm font-medium text-white hover:bg-blue-700 disabled:opacity-50"
                  >
                    {loginBusy ? "Memverifikasi..." : "Verifikasi OTP"}
                  </button>
                </div>
              </form>
            )}
          </div>
        </div>
      )}

      {/* Modal Tambah Profil */}
      {showAddProfile && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4">
          <div className="w-full max-w-md rounded-xl bg-white p-5 shadow-xl">
            <div className="flex items-center justify-between">
              <h3 className="text-base font-semibold text-slate-900">
                Tambah Profil Akun SRIKANDI
              </h3>
              <button
                type="button"
                onClick={() => setShowAddProfile(false)}
                className="text-slate-400 hover:text-slate-600"
              >
                <X className="h-5 w-5" />
              </button>
            </div>
            <form onSubmit={handleCreateProfile} className="mt-4 space-y-3">
              <div>
                <label className="block text-xs font-medium text-slate-700">
                  Kode Profil
                </label>
                <input
                  type="text"
                  required
                  value={newCode}
                  onChange={(e) => setNewCode(e.target.value)}
                  placeholder="mis. default atau tu_supd2"
                  className="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                />
              </div>
              <div>
                <label className="block text-xs font-medium text-slate-700">
                  Label Profil
                </label>
                <input
                  type="text"
                  required
                  value={newLabel}
                  onChange={(e) => setNewLabel(e.target.value)}
                  placeholder="mis. Akun SRIKANDI Pribadi"
                  className="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                />
              </div>
              <div>
                <label className="block text-xs font-medium text-slate-700">
                  Unit Kerja (Opsional)
                </label>
                <input
                  type="text"
                  value={newUnit}
                  onChange={(e) => setNewUnit(e.target.value)}
                  placeholder="mis. Ditjen Bina Pembangunan Daerah"
                  className="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                />
              </div>
              <div className="flex justify-end gap-2 pt-2">
                <button
                  type="button"
                  onClick={() => setShowAddProfile(false)}
                  className="rounded-lg border border-slate-300 px-4 py-2 text-sm text-slate-700"
                >
                  Batal
                </button>
                <button
                  type="submit"
                  className="rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800"
                >
                  Simpan Profil
                </button>
              </div>
            </form>
          </div>
        </div>
      )}

      {/* Modal Detail Progres Dokumen */}
      {detailDoc && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4">
          <div className="max-h-[90vh] w-full max-w-2xl overflow-y-auto rounded-xl bg-white p-6 shadow-xl">
            <div className="flex items-start justify-between gap-4">
              <div>
                <span className="rounded bg-slate-100 px-2 py-0.5 text-xs font-medium text-slate-700">
                  {MODULE_LABELS[detailDoc.moduleSource] ??
                    detailDoc.moduleSource}
                </span>
                <h3 className="mt-2 text-base font-semibold text-slate-900">
                  {detailDoc.nomorNaskah}
                </h3>
                <p className="mt-1 text-sm text-slate-700">
                  {detailDoc.perihal}
                </p>
              </div>
              <button
                type="button"
                onClick={() => setDetailDoc(null)}
                className="text-slate-400 hover:text-slate-600"
              >
                <X className="h-5 w-5" />
              </button>
            </div>

            <div className="mt-4 grid gap-2 rounded-lg bg-slate-50 p-3 text-xs text-slate-700 sm:grid-cols-2">
              <div>
                <strong>Status Terkini:</strong>{" "}
                {detailDoc.statusSrikandi || "-"}
              </div>
              <div>
                <strong>Tanggal:</strong>{" "}
                {detailDoc.tanggalNaskahRaw || detailDoc.tanggalSurat || "-"}
              </div>
              <div>
                <strong>Pengirim:</strong> {detailDoc.pengirim || "-"}
              </div>
              <div>
                <strong>Penerima:</strong> {detailDoc.penerima || "-"}
              </div>
            </div>

            {detailDoc.isiRingkas && (
              <div className="mt-4">
                <h4 className="text-xs font-semibold uppercase text-slate-500">
                  Isi Ringkas
                </h4>
                <p className="mt-1 whitespace-pre-wrap text-sm text-slate-700">
                  {detailDoc.isiRingkas}
                </p>
              </div>
            )}

            {Array.isArray(detailDoc.verifikatorJson) &&
              detailDoc.verifikatorJson.length > 0 && (
                <div className="mt-4">
                  <h4 className="text-xs font-semibold uppercase text-slate-500">
                    Daftar Verifikator
                  </h4>
                  <div className="mt-2 overflow-x-auto rounded border border-slate-200">
                    <table className="w-full text-left text-xs">
                      <tbody className="divide-y divide-slate-100">
                        {(detailDoc.verifikatorJson as string[][]).map(
                          (row, idx) => (
                            <tr
                              key={idx}
                              className={
                                idx === 0
                                  ? "bg-slate-50 font-semibold text-slate-700"
                                  : "text-slate-700"
                              }
                            >
                              {row.map((cell, cIdx) => (
                                <td key={cIdx} className="px-2.5 py-1.5">
                                  {cell}
                                </td>
                              ))}
                            </tr>
                          )
                        )}
                      </tbody>
                    </table>
                  </div>
                </div>
              )}

            {Array.isArray(detailDoc.penandatanganJson) &&
              detailDoc.penandatanganJson.length > 0 && (
                <div className="mt-4">
                  <h4 className="text-xs font-semibold uppercase text-slate-500">
                    Daftar Penandatangan
                  </h4>
                  <div className="mt-2 overflow-x-auto rounded border border-slate-200">
                    <table className="w-full text-left text-xs">
                      <tbody className="divide-y divide-slate-100">
                        {(detailDoc.penandatanganJson as string[][]).map(
                          (row, idx) => (
                            <tr
                              key={idx}
                              className={
                                idx === 0
                                  ? "bg-slate-50 font-semibold text-slate-700"
                                  : "text-slate-700"
                              }
                            >
                              {row.map((cell, cIdx) => (
                                <td key={cIdx} className="px-2.5 py-1.5">
                                  {cell}
                                </td>
                              ))}
                            </tr>
                          )
                        )}
                      </tbody>
                    </table>
                  </div>
                </div>
              )}

            {Array.isArray(detailDoc.linimasaJson) &&
              detailDoc.linimasaJson.length > 0 && (
                <div className="mt-4">
                  <h4 className="text-xs font-semibold uppercase text-slate-500">
                    Linimasa / Riwayat Progres
                  </h4>
                  <ul className="mt-2 space-y-1.5 rounded-lg border border-slate-200 bg-slate-50 p-3 text-xs text-slate-700">
                    {(detailDoc.linimasaJson as string[]).map((item, idx) => (
                      <li key={idx} className="whitespace-pre-wrap">
                        • {item}
                      </li>
                    ))}
                  </ul>
                </div>
              )}

            {detailDoc.attachments.length > 0 && (
              <div className="mt-4">
                <h4 className="text-xs font-semibold uppercase text-slate-500">
                  Lampiran Tersimpan
                </h4>
                <ul className="mt-2 space-y-2">
                  {detailDoc.attachments.map((att) => (
                    <li
                      key={att.id}
                      className="flex items-center justify-between rounded border border-slate-200 px-3 py-2 text-xs"
                    >
                      <div className="flex items-center gap-2">
                        <FileText className="h-4 w-4 text-blue-600" />
                        <span>{att.filename}</span>
                        <span className="text-slate-400">
                          ({Math.round(att.sizeBytes / 1024)} KB)
                        </span>
                      </div>
                      <a
                        href={`/api/srikandi/attachments/${att.id}`}
                        target="_blank"
                        rel="noreferrer"
                        className="inline-flex items-center gap-1 font-medium text-blue-600 hover:underline"
                      >
                        <CloudDownload className="h-3.5 w-3.5" />
                        Unduh
                      </a>
                    </li>
                  ))}
                </ul>
              </div>
            )}

            {detailDoc.detailUrl && (
              <div className="mt-4 border-t border-slate-200 pt-3">
                <a
                  href={detailDoc.detailUrl}
                  target="_blank"
                  rel="noreferrer"
                  className="inline-flex items-center gap-1.5 text-xs font-medium text-blue-600 hover:underline"
                >
                  <ExternalLink className="h-3.5 w-3.5" />
                  Buka Tautan Asli di Portal SRIKANDI
                </a>
              </div>
            )}
          </div>
        </div>
      )}
    </div>
  );
}
