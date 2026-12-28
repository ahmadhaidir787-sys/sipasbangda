"use client";

import React, { useEffect, useState } from "react";
import Link from "next/link";

interface SuratMasukItem {
  id: number;
  nomorAgenda: string;
  nomorAgendaSesditjen: string | null;
  nomorSurat: string;
  tanggalSurat: string;
  tanggalTerima: string;
  asalNama: string;
  perihal: string;
  sifatSurat: string;
  pimpinanPemberiArahan: string | null;
  status: string;
}

export default function SuratMasukClient({ canCreate }: { canCreate: boolean }) {
  const [items, setItems] = useState<SuratMasukItem[]>([]);
  const [q, setQ] = useState("");
  const [showForm, setShowForm] = useState(false);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");

  const [nomorSurat, setNomorSurat] = useState("");
  const [tanggalSurat, setTanggalSurat] = useState(new Date().toISOString().slice(0, 10));
  const [asalNama, setAsalNama] = useState("");
  const [perihal, setPerihal] = useState("");
  const [sifatSurat, setSifatSurat] = useState("BIASA");
  const [pimpinanPemberiArahan, setPimpinanPemberiArahan] = useState("DIRJEN");
  const [mediaPenerimaan, setMediaPenerimaan] = useState("FISIK");

  async function load(search = q) {
    const res = await fetch(`/api/surat-masuk?q=${encodeURIComponent(search)}`);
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
    const res = await fetch("/api/surat-masuk", {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({
        nomorSurat,
        tanggalSurat,
        asalNama,
        perihal,
        sifatSurat,
        pimpinanPemberiArahan,
        mediaPenerimaan,
      }),
    });
    const data = await res.json();
    if (!res.ok) {
      setError(data.error ?? "Gagal mencatat surat masuk.");
      return;
    }
    setNotice(`Surat masuk tercatat dengan Nomor Agenda: ${data.nomorAgenda}`);
    setNomorSurat("");
    setAsalNama("");
    setPerihal("");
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
            placeholder="Cari no. agenda, no. surat, asal, perihal..."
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
            {showForm ? "Tutup Form" : "+ Registrasi Surat Masuk"}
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
          className="bg-white rounded-xl border border-slate-200 p-5 grid grid-cols-1 md:grid-cols-3 gap-4"
        >
          <input
            type="text"
            required
            placeholder="Nomor Surat Asli"
            value={nomorSurat}
            onChange={(e) => setNomorSurat(e.target.value)}
            className="px-3 py-2 border border-slate-300 rounded-lg text-sm"
          />
          <input
            type="date"
            required
            value={tanggalSurat}
            onChange={(e) => setTanggalSurat(e.target.value)}
            className="px-3 py-2 border border-slate-300 rounded-lg text-sm"
          />
          <input
            type="text"
            required
            placeholder="Asal Surat / Instansi"
            value={asalNama}
            onChange={(e) => setAsalNama(e.target.value)}
            className="px-3 py-2 border border-slate-300 rounded-lg text-sm"
          />
          <input
            type="text"
            required
            placeholder="Perihal Surat"
            value={perihal}
            onChange={(e) => setPerihal(e.target.value)}
            className="px-3 py-2 border border-slate-300 rounded-lg text-sm md:col-span-3"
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
            value={pimpinanPemberiArahan}
            onChange={(e) => setPimpinanPemberiArahan(e.target.value)}
            className="px-3 py-2 border border-slate-300 rounded-lg text-sm"
          >
            <option value="DIRJEN">Arahan Dirjen</option>
            <option value="SESDITJEN">Arahan Sesditjen</option>
            <option value="TUPIM">Arahan Kasubbag TU Pimpinan</option>
          </select>
          <select
            value={mediaPenerimaan}
            onChange={(e) => setMediaPenerimaan(e.target.value)}
            className="px-3 py-2 border border-slate-300 rounded-lg text-sm"
          >
            <option value="FISIK">FISIK</option>
            <option value="SRIKANDI">SRIKANDI</option>
            <option value="EMAIL">EMAIL</option>
            <option value="LAINNYA">LAINNYA</option>
          </select>
          <div className="md:col-span-3">
            <button
              type="submit"
              className="px-4 py-2 bg-blue-700 hover:bg-blue-800 text-white rounded-lg text-sm font-medium"
            >
              Simpan & Buat Nomor Agenda
            </button>
          </div>
        </form>
      )}

      <div className="bg-white rounded-xl border border-slate-200 overflow-hidden">
        <div className="overflow-x-auto">
          <table className="w-full text-sm text-left">
            <thead className="bg-slate-50 text-slate-600 text-xs uppercase">
              <tr>
                <th className="px-4 py-3">No. Agenda</th>
                <th className="px-4 py-3">No. Surat & Tanggal</th>
                <th className="px-4 py-3">Asal & Perihal</th>
                <th className="px-4 py-3">Sifat</th>
                <th className="px-4 py-3">Status</th>
                <th className="px-4 py-3">Aksi</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100">
              {items.length === 0 ? (
                <tr>
                  <td colSpan={6} className="px-4 py-8 text-center text-slate-500">
                    Belum ada data surat masuk.
                  </td>
                </tr>
              ) : (
                items.map((item) => (
                  <tr key={item.id}>
                    <td className="px-4 py-3 font-mono text-xs">
                      <div className="font-semibold text-slate-900">
                        {item.nomorAgenda}
                      </div>
                      {item.nomorAgendaSesditjen && (
                        <div className="text-blue-700">
                          SES: {item.nomorAgendaSesditjen}
                        </div>
                      )}
                    </td>
                    <td className="px-4 py-3">
                      <div className="font-medium">{item.nomorSurat}</div>
                      <div className="text-xs text-slate-500">{item.tanggalSurat}</div>
                    </td>
                    <td className="px-4 py-3">
                      <div className="font-medium text-slate-900">{item.asalNama}</div>
                      <div className="text-xs text-slate-600 line-clamp-2">
                        {item.perihal}
                      </div>
                    </td>
                    <td className="px-4 py-3 text-xs">{item.sifatSurat}</td>
                    <td className="px-4 py-3">
                      <span className="px-2 py-0.5 rounded-full text-xs font-medium bg-blue-50 text-blue-700">
                        {item.status}
                      </span>
                    </td>
                    <td className="px-4 py-3">
                      <Link
                        href={`/lembar-disposisi?suratId=${item.id}`}
                        className="text-xs text-blue-700 hover:underline font-medium"
                      >
                        Disposisi
                      </Link>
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
