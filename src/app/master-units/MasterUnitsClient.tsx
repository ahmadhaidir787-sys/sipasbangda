"use client";

import React, { useEffect, useState } from "react";

interface UnitItem {
  id: number;
  unitCode: string;
  unitName: string;
  levelUnit: string;
  isActive: boolean;
}

export default function MasterUnitsClient() {
  const [units, setUnits] = useState<UnitItem[]>([]);
  const [unitCode, setUnitCode] = useState("");
  const [unitName, setUnitName] = useState("");
  const [levelUnit, setLevelUnit] = useState("ESELON_II");
  const [error, setError] = useState("");

  async function loadUnits() {
    const res = await fetch("/api/units");
    const data = await res.json();
    if (res.ok) setUnits(data.units);
  }

  useEffect(() => {
    loadUnits();
  }, []);

  async function handleCreate(e: React.FormEvent) {
    e.preventDefault();
    setError("");
    const res = await fetch("/api/units", {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ unitCode, unitName, levelUnit }),
    });
    const data = await res.json();
    if (!res.ok) {
      setError(data.error ?? "Gagal menambah unit.");
      return;
    }
    setUnitCode("");
    setUnitName("");
    loadUnits();
  }

  return (
    <div className="space-y-6">
      {error && (
        <div className="p-3 rounded-lg bg-red-50 border border-red-200 text-red-700 text-sm">
          {error}
        </div>
      )}

      <div className="bg-white rounded-xl border border-slate-200 p-5">
        <h2 className="text-base font-semibold mb-4">Tambah Unit Kerja</h2>
        <form onSubmit={handleCreate} className="grid grid-cols-1 md:grid-cols-4 gap-3">
          <input
            type="text"
            required
            placeholder="Kode (mis. DIT_SUPD5)"
            value={unitCode}
            onChange={(e) => setUnitCode(e.target.value.toUpperCase())}
            className="px-3 py-2 border border-slate-300 rounded-lg text-sm"
          />
          <input
            type="text"
            required
            placeholder="Nama Unit Kerja"
            value={unitName}
            onChange={(e) => setUnitName(e.target.value)}
            className="px-3 py-2 border border-slate-300 rounded-lg text-sm md:col-span-2"
          />
          <select
            value={levelUnit}
            onChange={(e) => setLevelUnit(e.target.value)}
            className="px-3 py-2 border border-slate-300 rounded-lg text-sm"
          >
            <option value="ESELON_I">ESELON_I</option>
            <option value="ESELON_II">ESELON_II</option>
            <option value="INTERNAL">INTERNAL</option>
            <option value="EKSTERNAL">EKSTERNAL</option>
          </select>
          <div className="md:col-span-4">
            <button
              type="submit"
              className="px-4 py-2 bg-blue-700 hover:bg-blue-800 text-white rounded-lg text-sm font-medium"
            >
              Tambah Unit
            </button>
          </div>
        </form>
      </div>

      <div className="bg-white rounded-xl border border-slate-200 overflow-hidden">
        <table className="w-full text-sm text-left">
          <thead className="bg-slate-50 text-slate-600 text-xs uppercase">
            <tr>
              <th className="px-4 py-3">Kode Unit</th>
              <th className="px-4 py-3">Nama Unit</th>
              <th className="px-4 py-3">Level</th>
              <th className="px-4 py-3">Status</th>
            </tr>
          </thead>
          <tbody className="divide-y divide-slate-100">
            {units.map((u) => (
              <tr key={u.id}>
                <td className="px-4 py-3 font-mono text-xs">{u.unitCode}</td>
                <td className="px-4 py-3">{u.unitName}</td>
                <td className="px-4 py-3">{u.levelUnit}</td>
                <td className="px-4 py-3">
                  <span className="px-2 py-0.5 rounded-full text-xs bg-emerald-50 text-emerald-700">
                    {u.isActive ? "Aktif" : "Nonaktif"}
                  </span>
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    </div>
  );
}
