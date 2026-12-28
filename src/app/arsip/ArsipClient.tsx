"use client";

import React, { useEffect, useState } from "react";

interface ArchiveFile {
  id: number;
  type: "SURAT_MASUK" | "SURAT_KELUAR";
  nomorAgenda: string;
  perihal: string;
  originalName: string;
  sizeBytes: number;
  versionNo: number;
  kategoriFile: string;
}

interface SuratRef {
  id: number;
  nomorAgenda: string;
  perihal: string;
}

export default function ArsipClient() {
  const [files, setFiles] = useState<ArchiveFile[]>([]);
  const [suratMasuk, setSuratMasuk] = useState<SuratRef[]>([]);
  const [suratKeluar, setSuratKeluar] = useState<SuratRef[]>([]);

  const [type, setType] = useState<"SURAT_MASUK" | "SURAT_KELUAR">("SURAT_MASUK");
  const [entityId, setEntityId] = useState<number>(0);
  const [file, setFile] = useState<File | null>(null);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");

  async function load() {
    const res = await fetch("/api/arsip");
    const data = await res.json();
    if (res.ok) {
      setFiles(data.files);
      setSuratMasuk(data.suratMasuk);
      setSuratKeluar(data.suratKeluar);
      if (data.suratMasuk.length > 0 && entityId === 0) {
        setEntityId(data.suratMasuk[0].id);
      } else if (data.suratKeluar.length > 0 && entityId === 0) {
        setType("SURAT_KELUAR");
        setEntityId(data.suratKeluar[0].id);
      }
    }
  }

  useEffect(() => {
    load();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  async function handleUpload(e: React.FormEvent) {
    e.preventDefault();
    setError("");
    setNotice("");
    if (!file || !entityId) {
      setError("Pilih surat dan berkas PDF terlebih dahulu.");
      return;
    }
    const fd = new FormData();
    fd.append("type", type);
    fd.append("entityId", String(entityId));
    fd.append("kategoriFile", "FINAL");
    fd.append("file", file);

    const res = await fetch("/api/files/upload", { method: "POST", body: fd });
    const data = await res.json();
    if (!res.ok) {
      setError(data.error ?? "Gagal mengunggah arsip.");
      return;
    }
    setNotice(`Berkas diunggah (SHA-256: ${String(data.sha256).slice(0, 12)}...).`);
    setFile(null);
    load();
  }

  const options = type === "SURAT_MASUK" ? suratMasuk : suratKeluar;

  return (
    <div className="space-y-6">
      {error && (
        <div className="p-3 rounded-lg bg-red-50 border border-red-200 text-red-700 text-sm">
          {error}
        </div>
      )}
      {notice && (
        <div className="p-3 rounded-lg bg-emerald-50 border border-emerald-200 text-emerald-700 text-sm">
          {notice}
        </div>
      )}

      <form
        onSubmit={handleUpload}
        className="bg-white rounded-xl border border-slate-200 p-5 grid grid-cols-1 md:grid-cols-3 gap-4"
      >
        <select
          value={type}
          onChange={(e) => {
            const t = e.target.value as "SURAT_MASUK" | "SURAT_KELUAR";
            setType(t);
            const list = t === "SURAT_MASUK" ? suratMasuk : suratKeluar;
            setEntityId(list[0]?.id ?? 0);
          }}
          className="px-3 py-2 border border-slate-300 rounded-lg text-sm"
        >
          {suratMasuk.length > 0 && <option value="SURAT_MASUK">Surat Masuk</option>}
          <option value="SURAT_KELUAR">Surat Keluar / Internal</option>
        </select>

        <select
          value={entityId}
          onChange={(e) => setEntityId(Number(e.target.value))}
          className="px-3 py-2 border border-slate-300 rounded-lg text-sm md:col-span-2"
        >
          {options.map((s) => (
            <option key={s.id} value={s.id}>
              [{s.nomorAgenda}] {s.perihal}
            </option>
          ))}
        </select>

        <input
          type="file"
          accept="application/pdf,.pdf"
          required
          onChange={(e) => setFile(e.target.files?.[0] ?? null)}
          className="text-sm md:col-span-2"
        />

        <button
          type="submit"
          className="px-4 py-2 bg-blue-700 hover:bg-blue-800 text-white rounded-lg text-sm font-medium"
        >
          Unggah PDF (Maks. 10 MB)
        </button>
      </form>

      <div className="bg-white rounded-xl border border-slate-200 overflow-hidden">
        <table className="w-full text-sm text-left">
          <thead className="bg-slate-50 text-slate-600 text-xs uppercase">
            <tr>
              <th className="px-4 py-3">Jenis & Agenda</th>
              <th className="px-4 py-3">Nama Berkas</th>
              <th className="px-4 py-3">Versi & Ukuran</th>
              <th className="px-4 py-3">Unduh</th>
            </tr>
          </thead>
          <tbody className="divide-y divide-slate-100">
            {files.length === 0 ? (
              <tr>
                <td colSpan={4} className="px-4 py-8 text-center text-slate-500">
                  Belum ada arsip digital yang diunggah.
                </td>
              </tr>
            ) : (
              files.map((f) => (
                <tr key={`${f.type}-${f.id}`}>
                  <td className="px-4 py-3">
                    <div className="font-mono text-xs font-semibold">
                      {f.nomorAgenda} ({f.type})
                    </div>
                    <div className="text-xs text-slate-600">{f.perihal}</div>
                  </td>
                  <td className="px-4 py-3 text-slate-800">{f.originalName}</td>
                  <td className="px-4 py-3 text-xs text-slate-600">
                    v{f.versionNo} · {Math.round(f.sizeBytes / 1024)} KB
                  </td>
                  <td className="px-4 py-3">
                    <a
                      href={`/api/files/download?type=${f.type}&id=${f.id}`}
                      className="text-xs text-blue-700 hover:underline font-medium"
                    >
                      Unduh PDF
                    </a>
                  </td>
                </tr>
              ))
            )}
          </tbody>
        </table>
      </div>
    </div>
  );
}
