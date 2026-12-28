"use client";

import React, { useEffect, useState } from "react";
import Link from "next/link";

interface SuratKeluarItem {
  id: number;
  nomorAgenda: string;
  nomorSurat: string | null;
  nomorDisposisi: string | null;
  tanggalSurat: string | null;
  unitPengolahName: string;
  tujuanNama: string;
  perihal: string;
  sifatSurat: string;
  status: string;
}

export default function SuratKeluarClient({ canCreate }: { canCreate: boolean }) {
  const [items, setItems] = useState<SuratKeluarItem[]>([]);
  const [q, setQ] = useState("");
  const [showForm, setShowForm] = useState(false);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");

  const [tujuanNama, setTujuanNama] = useState("");
  const [perihal, setPerihal] = useState("");
  const [nomorNotaDinas, setNomorNotaDinas] = useState("");
  const [sifatSurat, setSifatSurat] = useState("BIASA");
  const [status, setStatus] = useState("KONSEP");

  async function load(search = q) {
    const res = await fetch(`/api/surat-keluar?q=${encodeURIComponent(search)}`);
    const data = await res.json();
    if (res.ok) setItems(data.items);
  }

  useEffect(() => {
    load("");
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  async function handleCreate(e: React.FormEvent) {
    e.preventDefault();
    setError("");
    setNotice("");
    const res = await fetch("/api/surat-keluar", {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({
        tujuanNama,
        perihal,
        nomorNotaDinas: nomorNotaDinas || null,
        sifatSurat,
        status,
      }),
    });
    const data = await res.json();
    if (!res.ok) {
      setError(data.error ?? "Gagal mencatat surat keluar.");
      return;
    }
    setNotice(
      `Surat keluar tercatat (${data.nomorAgenda})${
        data.nomorDisposisi ? ` · No. Disposisi: ${data.nomorDisposisi}` : ""
      }`
    );
    setTujuanNama("");
    setPerihal("");
    setNomorNotaDinas("");
    setShowForm(false);
    load();
  }

  return (
    <div className="space-y-5">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <form
          onSubmit={(e) => {
            e.preventDefault();
            load(q);
          }}
          className="flex gap-2 flex-1 max-w-md"
        >
          <input
            type="text"
            placeholder="Cari no. agenda, no. disposisi, tujuan, perihal..."
            value={q}
            onChange={(e) => setQ(e.target.value)}
            className="flex-1 px-3 py-2 bg-white border border-slate-300 rounded-lg text-sm"
          />
          <button
            type="submit"
            className="px-4 py-2 bg-slate-800 text-white rounded-lg text-sm"
          >
            Cari
          </button>
        </form>

        {canCreate && (
          <button
            type="button"
            onClick={() => setShowForm((v) => !v)}
            className="px-4 py-2 bg-blue-700 hover:bg-blue-800 text-white rounded-lg text-sm font-medium"
          >
            {showForm ? "Tutup Form" : "+ Registrasi Surat Keluar"}
          </button>
        )}
      </div>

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

      {showForm && canCreate && (
        <form
          onSubmit={handleCreate}
          className="bg-white rounded-xl border border-slate-200 p-5 grid grid-cols-1 md:grid-cols-2 gap-4"
        >
          <input
            type="text"
            required
            placeholder="Tujuan Surat"
            value={tujuanNama}
            onChange={(e) => setTujuanNama(e.target.value)}
            className="px-3 py-2 border border-slate-300 rounded-lg text-sm"
          />
          <input
            type="text"
            placeholder="Nomor Nota Dinas (opsional)"
            value={nomorNotaDinas}
            onChange={(e) => setNomorNotaDinas(e.target.value)}
            className="px-3 py-2 border border-slate-300 rounded-lg text-sm"
          />
          <input
            type="text"
            required
            placeholder="Perihal"
            value={perihal}
            onChange={(e) => setPerihal(e.target.value)}
            className="px-3 py-2 border border-slate-300 rounded-lg text-sm md:col-span-2"
          />
          <select
            value={sifatSurat}
            onChange={(e) => setSifatSurat(e.target.value)}
            className="px-3 py-2 border border-slate-300 rounded-lg text-sm"
          >
            <option value="BIASA">BIASA</option>
            <option value="PENTING">PENTING</option>
            <option value="SEGERA">SEGERA</option>
            <option value="RAHASIA">RAHASIA</option>
            <option value="SANGAT_RAHASIA">SANGAT_RAHASIA</option>
          </select>
          <select
            value={status}
            onChange={(e) => setStatus(e.target.value)}
            className="px-3 py-2 border border-slate-300 rounded-lg text-sm"
          >
            <option value="KONSEP">KONSEP</option>
            <option value="DIPERIKSA">DIPERIKSA</option>
            <option value="MENUNGGU_PERSETUJUAN">MENUNGGU_PERSETUJUAN</option>
            <option value="DISETUJUI">DISETUJUI</option>
            <option value="DISPOSISI">DISPOSISI (Buat No. Disposisi)</option>
            <option value="DIKIRIM">DIKIRIM</option>
            <option value="SELESAI">SELESAI</option>
          </select>
          <div className="md:col-span-2">
            <button
              type="submit"
              className="px-4 py-2 bg-blue-700 hover:bg-blue-800 text-white rounded-lg text-sm font-medium"
            >
              Simpan Surat Keluar
            </button>
          </div>
        </form>
      )}

      <div className="bg-white rounded-xl border border-slate-200 overflow-hidden">
        <div className="overflow-x-auto">
          <table className="w-full text-sm text-left">
            <thead className="bg-slate-50 text-slate-600 text-xs uppercase">
              <tr>
                <th className="px-4 py-3">No. Agenda / Disposisi</th>
                <th className="px-4 py-3">Unit Pengolah</th>
                <th className="px-4 py-3">Tujuan & Perihal</th>
                <th className="px-4 py-3">Status</th>
                <th className="px-4 py-3">Cetak</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100">
              {items.length === 0 ? (
                <tr>
                  <td colSpan={5} className="px-4 py-8 text-center text-slate-500">
                    Belum ada data surat keluar.
                  </td>
                </tr>
              ) : (
                items.map((item) => (
                  <tr key={item.id}>
                    <td className="px-4 py-3 font-mono text-xs">
                      <div className="font-semibold text-slate-900">
                        {item.nomorAgenda}
                      </div>
                      {item.nomorDisposisi && (
                        <div className="text-emerald-700">{item.nomorDisposisi}</div>
                      )}
                    </td>
                    <td className="px-4 py-3 text-slate-700">{item.unitPengolahName}</td>
                    <td className="px-4 py-3">
                      <div className="font-medium text-slate-900">{item.tujuanNama}</div>
                      <div className="text-xs text-slate-600 line-clamp-2">
                        {item.perihal}
                      </div>
                    </td>
                    <td className="px-4 py-3">
                      <span className="px-2 py-0.5 rounded-full text-xs font-medium bg-indigo-50 text-indigo-700">
                        {item.status}
                      </span>
                    </td>
                    <td className="px-4 py-3">
                      {item.nomorDisposisi && (
                        <Link
                          href={`/cetak-disposisi?type=INTERNAL&id=${item.id}`}
                          className="text-xs text-blue-700 hover:underline font-medium"
                        >
                          Cetak Internal
                        </Link>
                      )}
                    </td>
                  </tr>
                ))
              )}
            </tbody>
          </table>
        </div>
      </div>
    </div>
  );
}
