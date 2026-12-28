"use client";

import React, { useEffect, useState } from "react";

interface PendingItem {
  id: number;
  nomorAgenda: string;
  nomorSurat: string;
  asalNama: string;
  perihal: string;
  status: string;
}

export default function VerifikasiClient() {
  const [items, setItems] = useState<PendingItem[]>([]);
  const [notice, setNotice] = useState("");

  async function load() {
    const res = await fetch("/api/surat-masuk?status=DITERIMA");
    const data = await res.json();
    if (res.ok) setItems(data.items);
  }

  useEffect(() => {
    load();
  }, []);

  async function handleAction(id: number, status: "TERVERIFIKASI" | "DITOLAK") {
    const res = await fetch(`/api/surat-masuk/${id}`, {
      method: "PATCH",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ status }),
    });
    if (res.ok) {
      setNotice(`Status surat diperbarui menjadi ${status}.`);
      load();
    }
  }

  return (
    <div className="space-y-4">
      {notice && (
        <div className="p-3 rounded-lg bg-emerald-50 border border-emerald-200 text-emerald-700 text-sm">
          {notice}
        </div>
      )}
      <div className="bg-white rounded-xl border border-slate-200 overflow-hidden">
        <table className="w-full text-sm text-left">
          <thead className="bg-slate-50 text-slate-600 text-xs uppercase">
            <tr>
              <th className="px-4 py-3">No. Agenda</th>
              <th className="px-4 py-3">No. Surat</th>
              <th className="px-4 py-3">Asal & Perihal</th>
              <th className="px-4 py-3">Aksi</th>
            </tr>
          </thead>
          <tbody className="divide-y divide-slate-100">
            {items.length === 0 ? (
              <tr>
                <td colSpan={4} className="px-4 py-8 text-center text-slate-500">
                  Tidak ada antrean surat yang menunggu verifikasi.
                </td>
              </tr>
            ) : (
              items.map((item) => (
                <tr key={item.id}>
                  <td className="px-4 py-3 font-mono text-xs">{item.nomorAgenda}</td>
                  <td className="px-4 py-3">{item.nomorSurat}</td>
                  <td className="px-4 py-3">
                    <div className="font-medium">{item.asalNama}</div>
                    <div className="text-xs text-slate-600">{item.perihal}</div>
                  </td>
                  <td className="px-4 py-3 flex gap-2">
                    <button
                      type="button"
                      onClick={() => handleAction(item.id, "TERVERIFIKASI")}
                      className="px-3 py-1 bg-emerald-600 text-white rounded text-xs"
                    >
                      Verifikasi
                    </button>
                    <button
                      type="button"
                      onClick={() => handleAction(item.id, "DITOLAK")}
                      className="px-3 py-1 bg-red-600 text-white rounded text-xs"
                    >
                      Tolak
                    </button>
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
