"use client";

import React, { useEffect, useState } from "react";
import Link from "next/link";

interface DisposisiRow {
  id: number;
  suratMasukId: number;
  nomorAgenda: string;
  nomorSurat: string;
  asalNama: string;
  perihal: string;
  tingkatPemberiArahan: string;
  nomorAgendaSesditjen: string | null;
  tanggalDisposisi: string;
  namaPemberiArahan: string;
  instruksi: string;
  tujuan: { id: number; unitCode: string; unitName: string; status: string }[];
}

interface SuratOpt {
  id: number;
  nomorAgenda: string;
  nomorSurat: string;
  perihal: string;
}

interface UnitOpt {
  id: number;
  unitCode: string;
  unitName: string;
}

export default function DisposisiClient({
  initialSuratId,
}: {
  initialSuratId?: number;
}) {
  const [disposisi, setDisposisi] = useState<DisposisiRow[]>([]);
  const [suratList, setSuratList] = useState<SuratOpt[]>([]);
  const [units, setUnits] = useState<UnitOpt[]>([]);

  const [suratMasukId, setSuratMasukId] = useState<number>(initialSuratId ?? 0);
  const [tingkat, setTingkat] = useState("DIRJEN");
  const [namaPemberi, setNamaPemberi] = useState("Direktur Jenderal Bina Bangda");
  const [instruksi, setInstruksi] = useState("");
  const [batasWaktu, setBatasWaktu] = useState("");
  const [selectedUnits, setSelectedUnits] = useState<number[]>([]);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");

  async function load() {
    const res = await fetch("/api/disposisi");
    const data = await res.json();
    if (res.ok) {
      setDisposisi(data.disposisi);
      setSuratList(data.suratMasuk);
      setUnits(data.units);
      if (!suratMasukId && data.suratMasuk.length > 0) {
        setSuratMasukId(data.suratMasuk[0].id);
      }
    }
  }

  useEffect(() => {
    load();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  function toggleUnit(uid: number) {
    setSelectedUnits((prev) =>
      prev.includes(uid) ? prev.filter((id) => id !== uid) : [...prev, uid]
    );
  }

  async function handleSubmit(e: React.FormEvent) {
    e.preventDefault();
    setError("");
    setNotice("");
    const res = await fetch("/api/disposisi", {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({
        suratMasukId,
        tingkatPemberiArahan: tingkat,
        namaPemberiArahan: namaPemberi,
        instruksi,
        batasWaktuDefault: batasWaktu || null,
        tujuanUnitIds: selectedUnits,
      }),
    });
    const data = await res.json();
    if (!res.ok) {
      setError(data.error ?? "Gagal menyimpan disposisi.");
      return;
    }
    setNotice("Disposisi berhasil dicatat dan didistribusikan.");
    setInstruksi("");
    setSelectedUnits([]);
    load();
  }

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
        onSubmit={handleSubmit}
        className="bg-white rounded-xl border border-slate-200 p-5 space-y-4"
      >
        <h2 className="font-semibold text-base">Buat Disposisi Baru</h2>

        <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
          <select
            value={suratMasukId}
            onChange={(e) => setSuratMasukId(Number(e.target.value))}
            className="px-3 py-2 border border-slate-300 rounded-lg text-sm md:col-span-2"
          >
            {suratList.map((s) => (
              <option key={s.id} value={s.id}>
                [{s.nomorAgenda}] {s.nomorSurat} — {s.perihal}
              </option>
            ))}
          </select>

          <select
            value={tingkat}
            onChange={(e) => setTingkat(e.target.value)}
            className="px-3 py-2 border border-slate-300 rounded-lg text-sm"
          >
            <option value="DIRJEN">Pimpinan: DIRJEN</option>
            <option value="SESDITJEN">Pimpinan: SESDITJEN</option>
            <option value="TUPIM">Pimpinan: KASUBBAG TU PIMPINAN</option>
          </select>

          <input
            type="text"
            required
            placeholder="Nama Pemberi Arahan"
            value={namaPemberi}
            onChange={(e) => setNamaPemberi(e.target.value)}
            className="px-3 py-2 border border-slate-300 rounded-lg text-sm"
          />

          <input
            type="date"
            value={batasWaktu}
            onChange={(e) => setBatasWaktu(e.target.value)}
            className="px-3 py-2 border border-slate-300 rounded-lg text-sm"
          />
        </div>

        <textarea
          required
          rows={3}
          placeholder="Instruksi / Arahan Disposisi..."
          value={instruksi}
          onChange={(e) => setInstruksi(e.target.value)}
          className="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm"
        />

        <div>
          <div className="text-xs font-medium text-slate-600 mb-2">
            Unit Tujuan Disposisi:
          </div>
          <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-2">
            {units.map((u) => (
              <label
                key={u.id}
                className="flex items-center gap-2 p-2 rounded-lg border border-slate-200 text-xs cursor-pointer"
              >
                <input
                  type="checkbox"
                  checked={selectedUnits.includes(u.id)}
                  onChange={() => toggleUnit(u.id)}
                />
                <span>
                  <b>{u.unitCode}</b> — {u.unitName}
                </span>
              </label>
            ))}
          </div>
        </div>

        <button
          type="submit"
          className="px-4 py-2 bg-blue-700 hover:bg-blue-800 text-white rounded-lg text-sm font-medium"
        >
          Simpan & Distribusikan Disposisi
        </button>
      </form>

      <div className="bg-white rounded-xl border border-slate-200 overflow-hidden">
        <div className="px-5 py-4 border-b border-slate-200 font-semibold text-base">
          Riwayat Disposisi Terbaru
        </div>
        <div className="divide-y divide-slate-100">
          {disposisi.map((d) => (
            <div key={d.id} className="p-4 flex flex-col md:flex-row md:items-center justify-between gap-3">
              <div className="space-y-1">
                <div className="text-xs font-mono text-slate-600">
                  Agenda: <b>{d.nomorAgenda}</b>{" "}
                  {d.nomorAgendaSesditjen ? `· SES: ${d.nomorAgendaSesditjen}` : ""} ·{" "}
                  {d.tanggalDisposisi}
                </div>
                <div className="font-medium text-sm text-slate-900">{d.perihal}</div>
                <div className="text-xs text-slate-600">
                  Arahan ({d.tingkatPemberiArahan}): {d.instruksi}
                </div>
                <div className="flex flex-wrap gap-1 pt-1">
                  {d.tujuan.map((t) => (
                    <span
                      key={t.id}
                      className="px-2 py-0.5 rounded bg-slate-100 text-slate-700 text-xs"
                    >
                      {t.unitCode} ({t.status})
                    </span>
                  ))}
                </div>
              </div>
              <div className="flex gap-2 shrink-0">
                <Link
                  href={`/cetak-disposisi?type=${d.tingkatPemberiArahan}&id=${d.id}`}
                  className="px-3 py-1.5 rounded border border-slate-300 text-xs font-medium hover:bg-slate-50"
                >
                  Cetak Lembar ({d.tingkatPemberiArahan})
                </Link>
              </div>
            </div>
          ))}
        </div>
      </div>
    </div>
  );
}
