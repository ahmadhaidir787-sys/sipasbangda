"use client";

import React, { useState } from "react";

interface TrackingResult {
  suratMasuk: {
    id: number;
    nomorAgenda: string;
    nomorSurat: string;
    asalNama: string;
    perihal: string;
    status: string;
    tanggalTerima: string;
  }[];
  suratKeluar: {
    id: number;
    nomorAgenda: string;
    nomorSurat: string | null;
    nomorDisposisi: string | null;
    tujuanNama: string;
    perihal: string;
    status: string;
  }[];
}

export default function TrackingClient() {
  const [q, setQ] = useState("");
  const [result, setResult] = useState<TrackingResult | null>(null);

  async function handleSearch(e: React.FormEvent) {
    e.preventDefault();
    const res = await fetch(`/api/tracking?q=${encodeURIComponent(q)}`);
    if (res.ok) {
      setResult(await res.json());
    }
  }

  return (
    <div className="space-y-6">
      <form onSubmit={handleSearch} className="flex gap-2 max-w-xl">
        <input
          type="text"
          required
          placeholder="Masukkan nomor agenda, nomor surat, atau perihal..."
          value={q}
          onChange={(e) => setQ(e.target.value)}
          className="flex-1 px-3 py-2 bg-white border border-slate-300 rounded-lg text-sm"
        />
        <button
          type="submit"
          className="px-4 py-2 bg-blue-700 text-white rounded-lg text-sm font-medium"
        >
          Lacak
        </button>
      </form>

      {result && (
        <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
          <div className="bg-white rounded-xl border border-slate-200 p-4">
            <h2 className="font-semibold text-sm mb-3">
              Surat Masuk ({result.suratMasuk.length})
            </h2>
            <div className="space-y-2">
              {result.suratMasuk.map((s) => (
                <div key={s.id} className="p-3 rounded-lg border border-slate-100 text-xs">
                  <div className="font-mono font-semibold">{s.nomorAgenda}</div>
                  <div className="text-slate-700 mt-0.5">{s.perihal}</div>
                  <div className="text-slate-500 mt-1">
                    {s.asalNama} · Status: <b>{s.status}</b>
                  </div>
                </div>
              ))}
            </div>
          </div>

          <div className="bg-white rounded-xl border border-slate-200 p-4">
            <h2 className="font-semibold text-sm mb-3">
              Surat Keluar ({result.suratKeluar.length})
            </h2>
            <div className="space-y-2">
              {result.suratKeluar.map((s) => (
                <div key={s.id} className="p-3 rounded-lg border border-slate-100 text-xs">
                  <div className="font-mono font-semibold">{s.nomorAgenda}</div>
                  <div className="text-slate-700 mt-0.5">{s.perihal}</div>
                  <div className="text-slate-500 mt-1">
                    {s.tujuanNama} · Status: <b>{s.status}</b>
                  </div>
                </div>
              ))}
            </div>
          </div>
        </div>
      )}
    </div>
  );
}
