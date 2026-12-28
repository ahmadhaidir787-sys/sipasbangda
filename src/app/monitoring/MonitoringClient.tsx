"use client";

import React, { useEffect, useState } from "react";

interface MonitoringTarget {
  id: number;
  unitCode: string;
  unitName: string;
  status: string;
  batasWaktu: string | null;
  nomorAgenda: string;
  nomorSurat: string;
  perihal: string;
  updates: {
    id: number;
    tanggalInformasi: string;
    kanalInformasi: string;
    statusBaru: string;
    catatan: string;
  }[];
}

export default function MonitoringClient({ canUpdate }: { canUpdate: boolean }) {
  const [items, setItems] = useState<MonitoringTarget[]>([]);
  const [activeId, setActiveId] = useState<number | null>(null);
  const [statusBaru, setStatusBaru] = useState("DIPROSES");
  const [kanalInformasi, setKanalInformasi] = useState("SISTEM");
  const [catatan, setCatatan] = useState("");
  const [notice, setNotice] = useState("");

  async function load() {
    const res = await fetch("/api/monitoring");
    const data = await res.json();
    if (res.ok) setItems(data.items);
  }

  useEffect(() => {
    load();
  }, []);

  async function handleUpdate(e: React.FormEvent) {
    e.preventDefault();
    if (!activeId) return;
    const res = await fetch("/api/monitoring", {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({
        disposisiTujuanId: activeId,
        kanalInformasi,
        statusBaru,
        catatan,
      }),
    });
    if (res.ok) {
      setNotice("Perkembangan tindak lanjut berhasil dicatat.");
      setActiveId(null);
      setCatatan("");
      load();
    }
  }

  return (
    <div className="space-y-5">
      {notice && (
        <div className="p-3 rounded-lg bg-emerald-50 border border-emerald-200 text-emerald-700 text-sm">
          {notice}
        </div>
      )}

      {activeId && canUpdate && (
        <form
          onSubmit={handleUpdate}
          className="bg-white rounded-xl border border-slate-200 p-5 space-y-3"
        >
          <div className="font-semibold text-sm">
            Catat Perkembangan Disposisi (#{activeId})
          </div>
          <div className="grid grid-cols-1 md:grid-cols-2 gap-3">
            <select
              value={statusBaru}
              onChange={(e) => setStatusBaru(e.target.value)}
              className="px-3 py-2 border border-slate-300 rounded-lg text-sm"
            >
              <option value="DITERIMA_UNIT">DITERIMA_UNIT</option>
              <option value="DIPROSES">DIPROSES</option>
              <option value="MENUNGGU_VERIFIKASI">MENUNGGU_VERIFIKASI</option>
              <option value="SELESAI">SELESAI</option>
            </select>
            <select
              value={kanalInformasi}
              onChange={(e) => setKanalInformasi(e.target.value)}
              className="px-3 py-2 border border-slate-300 rounded-lg text-sm"
            >
              <option value="SISTEM">SISTEM</option>
              <option value="WHATSAPP">WHATSAPP</option>
              <option value="TELEPON">TELEPON</option>
              <option value="EMAIL">EMAIL</option>
              <option value="RAPAT">RAPAT</option>
            </select>
          </div>
          <textarea
            required
            rows={2}
            placeholder="Catatan perkembangan tindak lanjut..."
            value={catatan}
            onChange={(e) => setCatatan(e.target.value)}
            className="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm"
          />
          <div className="flex gap-2">
            <button
              type="submit"
              className="px-4 py-2 bg-blue-700 text-white rounded-lg text-sm"
            >
              Simpan Perkembangan
            </button>
            <button
              type="button"
              onClick={() => setActiveId(null)}
              className="px-4 py-2 border border-slate-300 rounded-lg text-sm"
            >
              Batal
            </button>
          </div>
        </form>
      )}

      <div className="bg-white rounded-xl border border-slate-200 overflow-hidden">
        <table className="w-full text-sm text-left">
          <thead className="bg-slate-50 text-slate-600 text-xs uppercase">
            <tr>
              <th className="px-4 py-3">Agenda & Perihal</th>
              <th className="px-4 py-3">Unit Tujuan</th>
              <th className="px-4 py-3">Status</th>
              <th className="px-4 py-3">Aksi</th>
            </tr>
          </thead>
          <tbody className="divide-y divide-slate-100">
            {items.length === 0 ? (
              <tr>
                <td colSpan={4} className="px-4 py-8 text-center text-slate-500">
                  Belum ada data disposisi untuk dimonitor.
                </td>
              </tr>
            ) : (
              items.map((item) => (
                <tr key={item.id}>
                  <td className="px-4 py-3">
                    <div className="font-mono text-xs font-semibold">
                      {item.nomorAgenda}
                    </div>
                    <div className="text-xs text-slate-600">{item.perihal}</div>
                  </td>
                  <td className="px-4 py-3 text-slate-700">{item.unitName}</td>
                  <td className="px-4 py-3">
                    <span className="px-2 py-0.5 rounded-full text-xs font-medium bg-amber-50 text-amber-800">
                      {item.status}
                    </span>
                  </td>
                  <td className="px-4 py-3">
                    {canUpdate && (
                      <button
                        type="button"
                        onClick={() => setActiveId(item.id)}
                        className="px-3 py-1 rounded border border-slate-300 text-xs hover:bg-slate-50"
                      >
                        Update Progres
                      </button>
                    )}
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
